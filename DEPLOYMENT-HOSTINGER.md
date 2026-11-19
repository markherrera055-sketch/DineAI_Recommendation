# Deploying DineAI to Hostinger

**This guide moved to [DEPLOYMENT.md](DEPLOYMENT.md).**

The earlier version of this file described a two-site layout (the React app on the main domain
and Laravel on an `api.` subdomain). DineAI now deploys on **one domain**, `https://dineai.site`:
React at `/`, Laravel at `/api`, `/sanctum/csrf-cookie` and `/up`, with Git + SSH updates and the
scripts in `deploy/`. The subdomain settings in the old version (`APP_URL=https://api…`,
`SESSION_DOMAIN=.domain`, cross-origin CORS) no longer apply and must not be used.

The previous text is still available in Git history:
`git show 5f6130d:DEPLOYMENT-HOSTINGER.md`.
