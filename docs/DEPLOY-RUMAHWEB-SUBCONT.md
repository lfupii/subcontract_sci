# Deploy `subcont.tocpnsutbk.com` on Rumahweb

GitHub Actions builds the Next.js frontend as static files and deploys it through cPanel Web Disk over HTTPS/WebDAV on port 2078. This uses TLS encryption and avoids FTP passive data ports. The build runner uses PHP 8.5 to match the hosting PHP version and the resolved Composer dependencies. Laravel's application files and `.env` are uploaded to `public_html/api-subcont-app`, which is denied by Apache; only Laravel's `public` files are placed in the API document root `public_html/api-subcont`.

## Hosting paths

- Frontend document root: `public_html/subcont`
- API document root: `public_html/api-subcont`
- Private Laravel application: `public_html/api-subcont-app`
- Web Disk account root: `public_html`
- Web Disk server: `https://tocpnsutbk.com:2078`

Do not point either subdomain at the main domain's document root, `public_html`.

## GitHub Actions secrets

In the repository, open **Settings → Secrets and variables → Actions** and add:

| Secret | Value |
| --- | --- |
| `WEBDAV_URL` | `https://tocpnsutbk.com:2078` |
| `WEBDAV_USERNAME` | Full Web Disk username, for example `deploy-webdav@tocpnsutbk.com` |
| `WEBDAV_PASSWORD` | Password for the dedicated Web Disk account |
| `DB_HOST` | `localhost` |
| `DB_PORT` | `3306` |
| `DB_DATABASE` | Production database name |
| `DB_USERNAME` | Full cPanel database username, including account prefix |
| `DB_PASSWORD` | Production database user's password |
| `APP_KEY` | A stable Laravel key generated once, prefixed with `base64:` |
| `DEPLOY_MIGRATION_TOKEN` | A unique random value of at least 32 characters |
| `INITIAL_ADMIN_NAME` | Name for the initial application administrator |
| `INITIAL_ADMIN_EMAIL` | Email for the initial application administrator |
| `INITIAL_ADMIN_PASSWORD` | Strong password for the initial application administrator |

Never commit `.env` or place these values directly in a workflow file.

## First deployment

The workflow packages each deploy target into a ZIP archive and uploads the three archives over HTTPS/WebDAV, avoiding thousands of individual WebDAV file operations. It uploads a separate, uniquely named, token-protected PHP bootstrap file to the API document root, then calls it over HTTPS. The bootstrap extracts the archives into the frontend, private Laravel app, and API document root, runs Laravel migrations and the production bootstrap seeder, then deletes itself and the uploaded archives. The private app directory is denied by Apache. No cPanel Terminal or Cron Job is required. The production seeder creates the initial administrator only while the `users` table is empty; it does not seed the local `admin@local.test` account.

After adding all required secrets, push to `main` or run **Actions → Deploy subcontract app → Run workflow**. Check the API health endpoint at `https://api.subcont.tocpnsutbk.com/api/health` and open the frontend at `https://subcont.tocpnsutbk.com`.

The app database starts empty apart from vendor/component reference rows and the initial administrator. Import operational workbooks through the application after signing in.
