# Recipe: redaction rules

- Add a key: `Redactor::default()->withSensitiveKeys('national_id')` matches `nationalId`, `National-ID`, `national_id`.
- Exempt a harmless key that contains a trigger word: `withAllowedKeys('token_count')`.
- Add a value pattern: `withPattern('ticket', '/TKT-\d{6}/', 'TKT-[REDACTED]', ['tkt-'])`. Keep quantifiers bounded; a pattern that fails at runtime replaces the text with `[UNREDACTABLE: pattern failure]`.
- Personal data: `withPersonalData()` is opt-in and approximate (e-mail, CPF, CNPJ, Luhn cards, personal-data keys).
- Verify with `$redactor->redactArray([...])` in a test; check the encoded output does not contain the secret.
