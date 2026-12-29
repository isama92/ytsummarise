## Local development

- Flock serves this app at https://ytsummarise.test and runs its PostgreSQL 18 (5432) and Valkey (6379, used as Redis). The setup steps are in the README under "Local development".
- Flock starts neither Vite nor Horizon. `composer dev` runs both, and belongs to the user: ask before starting or stopping it.
- Production runs PostgreSQL, so do not switch the app to another database. The tests use in-memory SQLite and need none of these services.
- Valkey is shared with other sites on the machine. Never run `FLUSHALL` or `FLUSHDB`, and ask before `php artisan cache:clear`, which flushes all of Redis database 1.
