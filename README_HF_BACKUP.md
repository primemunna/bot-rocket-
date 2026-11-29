# Hugging Face private backup

The worker keeps Firebase as the fast primary database and periodically creates an encrypted backup on a private Hugging Face repository. The backup contains service source/data and platform metadata, but intentionally excludes account password hashes.

Configure either the simple pair:

- `HF_TOKEN`
- `HF_REPO_ID=Akshaydevji/Bot`
- `HF_REPO_TYPE=space`

or up to 50 fallback pairs:

- `HF_TOKEN_1` + `HF_REPO_1` + optional `HF_REPO_TYPE_1`
- ...
- `HF_TOKEN_50` + `HF_REPO_50` + optional `HF_REPO_TYPE_50`

Also set `BACKUP_ENCRYPTION_KEY` to a long random secret and keep it only in Render Secrets. Do not put tokens in Firebase, source files, or the browser.
