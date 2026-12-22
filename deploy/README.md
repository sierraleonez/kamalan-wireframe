# Deploying Kamalan

Merging to `main` deploys to https://kamalan.co.id:

    pull request → test
    merge to main → test → deploy to Hostinger → tag v1.0.N

Production backs up its database, migrates, switches release and checks the site. `/version.txt` shows
the live commit. Staging (https://kamalan.eventaries.cloud) is separate: run `deploy/deploy.sh` there.

To pause deploys, set the repository variable `DEPLOY_ENABLED` to `false`.

## When something goes wrong

- **Unhealthy, no migrations ran:** production switches back by itself.
- **Unhealthy after migrations, or a migration failed:** it does not switch back, because old code may
  not work with the new database. The log names the backup in `~/deploy/kamalan/backups`.
- **Manual rollback (code only):** on Hostinger, pick a name from `ls ~/deploy/kamalan/releases`:

      bash ~/deploy/kamalan/current/deploy/prod-activate.sh --rollback <release>

Backups hold personal data and are not deleted automatically.

## One-time setup

1. Run `prod-setup.sh` on Hostinger and edit `~/deploy/kamalan/shared/.env`.
2. In GitHub, create the environment `production`, limited to the `main` branch, with the secrets
   `PROD_SSH_KEY`, `PROD_KNOWN_HOSTS`, `PROD_HOST`, `PROD_PORT` and `PROD_USER`. Use a new key only for this.
3. Set the repository variable `DEPLOY_ENABLED` to `true`.

The first release replaces `public_html` with a link and keeps the old directory as
`public_html.before-pipeline`.
