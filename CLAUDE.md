# CCDF Shift Logbook (WordPress plugin)

WordPress plugin, current version 3.17.13. Source is in `Shift Logbook plugin _v3.17.13_/ccdf-shift-logbook/`.

- GitHub: `jduda204/ShiftLogs` - **PUBLIC REPOSITORY.** Everything committed and pushed here is visible to the whole internet, permanently.
- Before any push: no client or employee data, no real names or logs, no database dumps, no credentials, no `wp-config.php`, no salts. Ask Jim if unsure.

## Project notes
- The two `.zip` files, the update `.json` and the version-history `.bundle` appear to be release artifacts. Do not regenerate or edit them unless Jim asks, and keep the version number identical everywhere when releasing.
- `.vscode/` and local editor settings are ignored on purpose.
- The user guide PDF sits at the top level. Keep it in step with the plugin version.

## Working rules (apply in every tool: Claude, Freebuff, VS Code agents, local models)

1. **Start of every session:** run `git status`, then `git pull --ff-only`. If there is uncommitted work, commit or stash it first. If the pull reports the branches have diverged, stop and ask Jim; do not merge or rebase on your own.
2. **Stay on the current branch** unless Jim asks you to switch.
3. **Commit small and often** with a clear message saying what changed and why. **Push when a task is finished** (`git push`) so every other tool sees the work.
4. **Never commit secrets:** `.env*` files, API keys, tokens, passwords, OAuth secrets, `wp-config.php`, private keys. Only `.env.example`-style files with placeholder values belong in Git. Before committing, check the staged diff for anything that looks like a key.
5. **Never without Jim's explicit yes:** force-push, rewrite history, delete a branch or repo, change repo visibility, or delete/overwrite his files. Prefer the Recycle Bin or an `_archive` folder over deleting.
6. **At the end of a task, report:** which files changed, the commit message, and whether it was pushed.
7. **Private by default.** If a repo may be published later, keep it ready for that: no personal data, no machine-specific paths, no credentials in code or history.