# Recipe: tenant and request scope

```php
$base = new Logger('app', [$handler]);                 // process lifetime
$perRequest = $base->withTenant($tenant)->withCorrelationId($id);   // request lifetime
$perRequest->info('...');
```

- Scope fields land in `extra` and win over processors and call context. A caller context key named `tenant_id` stays in `context` and cannot impersonate the scope.
- Pass `$perRequest` explicitly to services. Do not put it in a container singleton.
- Tests: two derived loggers over one `InMemoryHandler` must yield records with their own `extra`; include a Fiber interleaving case.
