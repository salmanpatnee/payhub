# Automatic deployment (CI/CD) guide

This guide explains how PayHub updates its servers by itself. You push code to GitHub, and a robot copies it to the servers. Nobody needs to SSH in and run `git pull`.

For the first install of a new server (database, `.env`, web folder), see [deployment.md](deployment.md). This guide is only about updating servers that already run PayHub.

## 1. What it does

- Push to `staging`: the staging server updates by itself.
- Push to `master`: every production server in the list below updates.
- You can also start a deploy by hand from the Actions tab, with an optional **dry run** that copies nothing.

The robot is GitHub Actions. It has two recipe files in `.github/workflows/`:

| File | When it runs | Where it deploys |
|---|---|---|
| `deploy-staging.yml` | push to `staging`, or by hand | the staging server |
| `deploy-production.yml` | push to `master`, or by hand | every server in the `target` list |

## 2. What happens in one deploy

1. The robot downloads the code from GitHub.
2. It installs PHP 8.3 and builds the `vendor/` folder (`composer install --no-dev`). The servers do not need Composer. `public/build` is already committed, so no Node build is needed either.
3. It logs in to the server with an SSH key and copies only the files that changed (rsync). It never deletes anything, and it skips `.env` and `storage/`.
4. It logs in again and runs `php artisan migrate --force` and `php artisan optimize:clear`.

If any step fails, the later steps do not run.

## 3. The servers

Each server is a GitHub **Environment** with its own secrets. The name in the first column is the entry in the `target` list in `deploy-production.yml` (GitHub ignores upper and lower case).

| Environment | Site | Host type | Project folder |
|---|---|---|---|
| `production` | payhub.bestsolutionadvisor.com | Hostinger | see its `APP_PATH` |
| `prismconsultant` | prismconsultant.co.uk/payhub | Hostinger | `/home/u193562816/payhub-app` |
| `britishhub` | britishhub.co.uk/checkout (`/payhub` kept as a second link) | Hostinger | `/home/u486559698/payhub-bh` |
| `deepsync` | deepsynctechnologies.com/payhub | Hostinger | `/home/u486559698/payhub-app` |
| `skybridge` | skybridgedigitals.com/payhub | Hostinger | `/home/u486559698/payhub-skybridge` |
| `brandscript` | brandscript.net/payhub | cPanel | `/home/brandscri/payhub-app` |
| `visionaryalpha` | visionaryalphaltd.co.uk/payhub | cPanel | `/home/visionaryalphalt/payhub-app` |
| `EBIT` | ebit-solutions.com/payhub | cPanel | `/home/ebitsolut/payhub-app` |
| `ESB` | esbsolutionsllc.com/payhub | cPanel | `/home/esbsolutionsl/payhub-app` |
| `AltDelta` | altdelta site /payhub | cPanel | `/home/altdelta/payhub-app` |

Staging (`payhub_staging` on the Hostinger account `u129819864`) uses the repository level secrets, not an Environment.

Every Environment holds five secrets: `SSH_HOST`, `SSH_PORT`, `SSH_USER`, `SSH_KEY` and `APP_PATH`. An Environment can also have a variable `PHP_BIN`. If it is missing, the workflow uses `/opt/alt/php83/usr/bin/php`. Only `brandscript` sets it (`/usr/local/bin/php`).

**Folder installs (`/payhub`):** the project lives outside the web folder, and `public_html/payhub` is a link to the project's `public/` folder. `APP_PATH` is always the project folder, never the web folder.

**Approval:** only the `production` Environment has a required reviewer. When you push to `master`, it waits for you to click Approve. The other servers start straight away, with no pause.

The central dashboard (`payhub_central`) is a different app and is not part of this setup.

## 4. Everyday use

**Deploy staging:** push to the `staging` branch. Open the Actions tab to watch it.

**Deploy production:**
1. Test on staging first.
2. Merge `staging` into `master` and push. Run `php artisan test --parallel` before merging (see the note on the known failing test in section 8).
3. A run called "Deploy production" starts. Approve `production` when asked.
4. Open a site and check it (section 6).

**Dry run (a safe practice run):** Actions, "Deploy production", Run workflow, branch `master`, tick `dry_run`. It lists the files it would copy and changes nothing. Use it after changing the server list or the copy rules, and for every new server.

**Push without deploying:** put `[skip ci]` in the commit message. The workflows will not start. You can still deploy later by hand.

## 5. Add a new server

Do these in order. Use a dry run before the real one.

1. **Find the facts.** On the server, run:
   ```
   ls -la ~/public_html/payhub
   /opt/alt/php83/usr/bin/php -v
   ```
   The first command should show a link to `<project folder>/public`. The second should show PHP 8.3. On cPanel, also run `which php`.
2. **Add the deploy key.** On the server account, add the one deploy public key line to the guest list:
   ```
   mkdir -p ~/.ssh && chmod 700 ~/.ssh
   echo "PASTE_THE_PUBLIC_KEY_LINE" >> ~/.ssh/authorized_keys
   chmod 600 ~/.ssh/authorized_keys
   ```
   Always use `>>`. A single `>` would erase your own key and lock you out. Servers on the same account only need this once.
3. **Create the GitHub Environment.** Settings, Environments, New environment. Add the five secrets (section 3). Add `PHP_BIN` as a variable only if PHP is not at the default path. Reviewers are optional.
4. **Add the name to `target`** in `deploy-production.yml`. It must match the Environment name.
5. **Commit and merge to `master`** (with `[skip ci]` if you do not want it to deploy yet).
6. **Run a dry run**, then a real run, then open the site and check it.

## 6. Check a deploy worked

A green run only means no step failed. Also check:

- The login page loads: `https://<site>/payhub/login`. Log in and open a payment page and an admin page.
- On the server, inside the project folder: `/opt/alt/php83/usr/bin/php artisan migrate:status | tail`. Nothing should say "Pending".
- Sentry has no new errors after the deploy time.
- If a page still looks old, PHP may be holding the old code in memory (opcache). In hPanel, open Advanced, PHP Configuration and click Save.

## 7. If something goes wrong

| What you see | Likely reason | What to do |
|---|---|---|
| `Permission denied (publickey)` | the deploy key is not in that account's `authorized_keys`, or `SSH_KEY` or `SSH_USER` is wrong | check the key line, file permissions and the secrets. A common slip is the wrong `SSH_USER` copied from another server |
| `405 Method Not Allowed` after a deploy | cached routes or config built by the server | the deploy now only clears caches. Run `php artisan optimize:clear` on that server |
| Blank page, script files return HTML | the web folder is not a link to `public/` (see deployment.md) | fix the link layout |
| A job fails at the Laravel commands step | wrong PHP path | set the `PHP_BIN` variable on that Environment |
| A new server deploys to the staging folder | the Environment name in `target` does not match, so GitHub made an empty one that falls back to the staging secrets | rename it to match exactly, then dry run first |
| The first run to a server is slow | it uploads the whole `vendor/` folder once | wait. Later runs send only changes |
| A job waits and never starts | `production` is waiting for approval | open the run and click Review deployments |

**Undo a bad deploy:** the simple way is to revert the commit on `master` and push again. There is no instant rollback.

## 8. Good to know

- **No `--delete`.** A file you delete from the repo stays on the servers. This is harmless for code, and it keeps `.env` and uploads safe.
- **Hand edits are lost.** rsync overwrites any code file that differs. Edit in the repo, never on a server. `.env` and `storage/` are never touched.
- **No tests in the deploy.** The workflows deploy whatever is on the branch. Run `php artisan test --parallel` yourself before merging to `master`. One test, `CloverAttemptLogTest`, already fails on the development machine (a stray Inertia SSR request). It is not caused by the deploy.
- **Migrations run on every deploy** with `--force`. A bad migration goes straight to the live database, so check migrations on staging first.
- **Opcache is not reset by the workflow.** If code looks old after a deploy, see section 6.
- **Keep the private key safe.** It lives only in GitHub secrets and on the staging account. Never commit it, paste it in chat, or save it in the project. Delete local copies after you add it to GitHub. To stop all deploys to a server, remove the deploy key line from its `authorized_keys`. Your own login is not affected.
- **Branches:** work on `feature/...` or `fix/...`, merge into `staging`, then into `master`.
