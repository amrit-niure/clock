# Local Audit Trail

This is the Job4Online instance's open local audit trail implementation. It is
independent of Kimai's commercial Audit Trail bundle.

It records create, update, and delete changes for timesheets, companies,
projects, activities, users, system configuration, and invoices. It also records
authentication events from the local frontend authentication plugin: successful
logins, failed logins, two-factor challenges, and logouts. The React frontend
exposes the history at `/audit` for users with `audit_logs`.

The database table is created with:

```text
php bin/console kimai:bundle:audittrail:install
```

The plugin only records changes after installation. It does not reconstruct
history that happened before the table existed.
