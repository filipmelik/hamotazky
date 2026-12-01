# HamOtazky.cz

Web for learning Czech HAM radio test questions. 

Available on [https://hamotazky.cz/](https://hamotazky.cz/)

## Design goals
- Simple UI
- Mobile first
- Stateless

## Question database
`filestorage/hamtest.sqlite3` is the question database released in the admin (api.testy.cloud) plus web-only
tables (topic slugs and groups, `config/hamtest-web-tables.sql`). `bin/sync-questions.php` downloads a newly
released version, adds those tables, checks the result and only then replaces the file:

```bash
HAMTEST_API_KEY=… php bin/sync-questions.php          # no-op when the version is already the released one
HAMTEST_API_KEY=… php bin/sync-questions.php --force  # download and rebuild anyway
```

- GitHub: the `Sync questions` workflow runs it hourly and commits the file (repository secret `HAMTEST_API_KEY`).
- Web server: run it from cron as the user that owns the app files, e.g. every 10 minutes:
  `*/10 * * * * cd /srv/websitestuff/nginx/hamotazky && HAMTEST_API_KEY=… php bin/sync-questions.php`
- When the admin adds a topic, add its slug and group to `config/hamtest-web-tables.sql`; until then the sync
  refuses the new version and keeps the current file.

## Who did this
Filip OK1GOD