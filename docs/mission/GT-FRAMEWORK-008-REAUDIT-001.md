# GT-FRAMEWORK-008-REAUDIT-001

## Retomada

- Findings de redaction, identidade do record, falhas de componentes, JSON e permissões foram corrigidos.
- `composer check`, benchmark e CI final 11/11 passaram no SHA funcional `2ad6f4a7d98d7c9ef0f0dc7f81d4fc9ca67f334a`.
- Contratos candidatos atualizados; nenhuma tag, release ou publicação Packagist foi criada.
- Próximo passo: revisão independente do relatório e decisão de release fora desta missão.

## Veredito

**APROVADO** para prosseguir à etapa de release review da candidata `gouveatech/logging v0.1.0`. Não foi criada tag, release nem publicação Packagist.

SHA funcional inicialmente auditado: `abebf48107663ba7742f8bc6957c674c7518d82a`

HEAD documental inicial: `8f27bd924ebaaccc88099133832ab85063208ef6`

SHA funcional final: `2ad6f4a7d98d7c9ef0f0dc7f81d4fc9ca67f334a`

## Achados e correções

1. **Falha de processor, formatter ou handler podia expor texto arbitrário.** `FailureFactory` copiava a mensagem da exceção para `HandlerFailure`; padrões de redação não conseguem provar que essa mensagem é segura. Agora o relatório contém apenas componente, classe da exceção e a razão fixa `details omitted for confidentiality`. Teste adversarial cobre `FailurePolicy::Report` e `FailurePolicy::Throw`.
2. **Um processor podia trocar identidade e severidade do record.** Isso podia alterar channel, timestamp ou rebaixar a severidade antes de um `FilterHandler`. O logger agora preserva channel, level e timestamp da chamada original, aplica escopo confiável por último e aceita do processor a transformação de message, context e extra. Teste confirma que um `Error` continua elegível para handler `Error` e que tenant/correlation não são forjados.
3. **Valores sensíveis podiam reaparecer em outro campo.** Redaction ocorria campo a campo; um valor sob `api_key` podia ser copiado para message ou exceção. A nova redação de record recolhe strings não vazias e números finitos de chaves sensíveis e os remove de message, context, extra, mensagem/código/caminho/trace de exceções antes de qualquer handler. Se a leitura limitada for incompleta ou encontrar objeto/recurso opaco sob chave sensível, os campos textuais falham fechados para `[REDACTED]`.
4. **O próprio nome de uma chave sensível podia carregar um segredo.** A saída agora usa a chave genérica `[REDACTED]` junto com o valor substituto. A memoização interna guarda fingerprint SHA-256 do nome, não o nome bruto. Teste inclui canário no nome e inspeção serializada do redactor.
5. **JSON podia deixar controles bidirecionais Unicode visíveis.** O encoder deixou de emitir Unicode sem escape; JSON e campos estruturados em texto escapam bidi e separadores de linha, preservando o valor depois de decodificar JSON.
6. **A permissão inicial do arquivo podia ser mais ampla que a configurada.** Arquivos POSIX novos e rotações são criados sob uma umask temporária que faz a criação ocorrer diretamente no modo solicitado. A criação usa abertura exclusiva e fecha o handle inicial antes de reabrir em `a+b`; assim conserva append entre processos. Removemos `chmod` por caminho na abertura de arquivos existentes, que concorria com rotação. Modos POSIX agora exigem leitura/escrita do proprietário e não aceitam bits de execução; Windows continua usando ACLs e ignora bits POSIX.

As primeiras execuções de CI revelaram duas regressões no trabalho de permissões: `chmod` por pathname competia com rotação e a criação exclusiva não tinha semântica de append. Ambas foram corrigidas. A execução final confirma concorrência sem perda ou linha truncada.

## Contratos e conformidade

- PSR-3: os oito níveis permanecem implementados; nível inválido segue lançando `Psr\Log\InvalidArgumentException`; interpolation e `Stringable` mantêm o contrato existente; contexto `exception` continua renderizado e limitado.
- Alterações candidatas deliberadas: nomes de chaves sensíveis são substituídos na saída; razão de falha deixa de incluir a mensagem original; processors não podem mudar channel/level/timestamp; `fileMode` POSIX executável ou sem owner read/write é rejeitado. Nenhuma versão estável havia sido publicada.
- Estado do record, escopo, handlers, filtros, canais, Core opcional e integrações existentes foram cobertos pela suíte, sem dependência ou alteração de schema introduzida.
- JSON agora escapa Unicode no wire format; conteúdo Unicode recuperado após parse não muda.

## Testes e qualidade

Ambiente local: PHP 8.5.13, Windows, Composer 2.9.5.

- `composer check`: validate strict, PHP lint (54 arquivos), PHPUnit, PHPStan máximo, Composer audit e demo, tudo aprovado.
- PHPUnit: **238 testes, 13.087 assertions, 7 skips**. Os skips locais são limitações demonstradas do Windows para bits POSIX, criação de symlinks/directory symlink e exclusão de arquivo aberto. A CI executou a matriz Windows e Ubuntu.
- Composer audit: nenhum advisory encontrado.
- Code Audit `scan --changed`: zero findings. `git-meta`: zero findings de autoria. Job correspondente também passou na CI final.
- CI final para SHA `2ad6f4a7d98d7c9ef0f0dc7f81d4fc9ca67f334a`: **11/11 jobs verdes**, PHP 8.1–8.5 em Ubuntu e Windows, mais Code Audit/Git metadata. [Execução CI #9](https://github.com/gouveatech/logging/actions/runs/50621051040).

## Benchmark reproduzível

`composer benchmark`, PHP 8.5.13/Windows. Cada cenário usa processo PHP isolado, 500 warm-ups e 5.000 chamadas medidas (20.000 em `volume`). Os números são desta máquina/build; não sustentam comparação com Monolog, Laravel ou Symfony.

| Cenário | Mediana µs | p95 µs | Registros/s | Pico KiB |
|---|---:|---:|---:|---:|
| discarded | 0.90 | 0.90 | 986,914 | 1,928 |
| simple | 10.40 | 11.00 | 91,320 | 1,935 |
| context | 69.90 | 82.20 | 13,776 | 1,937 |
| redaction | 109.90 | 127.20 | 8,778 | 1,937 |
| handlers | 68.50 | 80.40 | 14,074 | 1,937 |
| json | 79.50 | 91.60 | 12,152 | 1,959 |
| text | 78.90 | 90.60 | 12,199 | 1,967 |
| file | 119.40 | 146.10 | 7,935 | 2,013 |
| volume | 120.70 | 150.20 | 7,855 | 3,349 |

## Limitações comprovadas

- Texto livre sem cópia em chave sensível e sem padrão conhecido não pode ser identificado com garantia. Consumidores devem colocar segredos em context sob chave sensível.
- Se o diretório de logs for gravável por atacante, as APIs de arquivo baseadas em pathname do PHP não eliminam toda substituição concorrente do diretório entre validação e abertura. O diretório deve pertencer ao usuário da aplicação e não ser gravável por terceiros.
- Os bits de modo POSIX não se aplicam no Windows; ali a política de acesso depende das ACLs do sistema.

## Publicação

Commits funcionais enviados a `main` com identidade `Angelo Gouvea <256850759+angelogouvea-lab@users.noreply.github.com>`. O SHA final aprovado acima corresponde ao código coberto pela CI verde. Este relatório foi publicado em commit documental separado e não introduz mudança funcional adicional.
