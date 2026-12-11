# CI/CD for Shared Hosting with GitHub Actions: Plain Explanation

Source: "CI/CD Is Not Only for the Cloud: Building a CI/CD Pipeline for Shared Hosting Using GitHub Actions" by Solomon Nnajieze (Dec 2025).
https://dev.to/snnajieze/cicd-is-not-only-for-the-cloud-building-a-cicd-pipeline-for-shared-hosting-using-github-actions-4c4h

The full workflow file is not copied here. Copy it from the article's Step 4.

## The big idea

Many people think automatic deploys need cloud servers or Docker. The author shows it also works on cheap shared hosting, as long as you have SSH access. Whenever you push to the `main` branch on GitHub, a robot copies the changed files to your server and runs the Laravel update commands.

## How it flows

1. You push code to GitHub.
2. GitHub Actions (a free robot computer) starts.
3. The robot connects to your server over SSH.
4. It sends only the changed files (using `rsync`).
5. It runs the Laravel commands (migrate, clear caches).

## Why shared hosting is tricky

- **Limited control.** No root access, can't install system tools, and the server has no npm.
- **SSH key problems.** The wrong key format or key location gives "Permission denied (publickey)".
- **Accidental deletion.** `rsync --delete` can wipe your `.env` and `storage` files.

## Step 1: Make an SSH key

A password-free login key for the robot.

- Turn on SSH in cPanel under "Manage Shell".
- Run `ssh-keygen -t ed25519 -f github_actions_key -N ""`.
- `-N ""` means no passphrase, because the robot can't type one.
- You get two files. The private one (`github_actions_key`) is the secret. The public one (`.pub`) is what the server checks against.
- Test it by logging in from your own machine. If no password is asked, the robot will work too.

## Step 2: Tell the server to trust the key

```
cat ~/.ssh/github_actions_key.pub >> ~/.ssh/authorized_keys
chmod 600 ~/.ssh/authorized_keys
chmod 700 ~/.ssh
```

This adds the public key to the list of allowed keys and locks the file permissions.

## Step 3: Save secrets in GitHub

Repo: Settings → Secrets and variables → Actions → New repository secret. Add five:

- `APP_PATH`: the app's folder on the server.
- `SSH_HOST`: your domain or server IP.
- `SSH_KEY`: the contents of the **private** key (not the `.pub` file).
- `SSH_PORT`: the SSH port (Namecheap uses something like 21098).
- `SSH_USER`: your hosting username.

Secrets keep passwords and keys out of your code.

## Step 4: The workflow file

Lives at `.github/workflows/main.yml`. Parts:

- **Trigger:** runs only when you push to `main`.
- **Checkout** (`actions/checkout@v4`): downloads your code onto the robot.
- **Setup PHP** (`shivammathur/setup-php@v2`): installs PHP 8.2 on the robot.
- **rsync step** (`burnett01/rsync-deployments`): uploads files to the server. Skips `.env`, `storage/`, `bootstrap/cache/`, `.git` and `.htaccess`, so live data isn't overwritten.
- **SSH step** (`appleboy/ssh-action`): logs in and runs `php artisan migrate --force`, `optimize:clear`, `config:cache`, `route:cache` and `view:cache`.

## Why rsync

It sends only changed files, so it is faster and lighter on the server. It does not delete anything unless you add `--delete`. The author says to avoid `--delete` on shared hosting.

## Best practices

- Never commit `.env`.
- Use SSH keys, not passwords.
- Test SSH by hand first.
- Don't touch runtime folders.
- Check file permissions after a deploy.

## Bonus tips

- **`.htaccess`:** If visitors see a file list, add a rule in the parent folder that points traffic into `public/`.
- **No npm on the server:** Run `npm run build` on your machine and commit the `public/build` folder. PayHub already does this.

## Things the article doesn't cover (notes)

- **No tests:** It deploys whatever is on `main`, even if it is broken.
- **Migrations run on every push:** A bad migration goes straight to the live database.
- **Excluded folders:** New files in `storage/` and `bootstrap/cache/` are never uploaded. This is intended.
- **Missing for PayHub:** No opcache reset, and it only handles one server.

## Idea for PayHub

Keep this pattern, but add a test step and a list of servers, so one push updates all of them.
