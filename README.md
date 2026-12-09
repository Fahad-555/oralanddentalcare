# Oral and Dental Care — oralanddentalcare.pk

Static website for Oral and Dental Care, a dental clinic on District Jail Road,
Multan (beside Nishtar Institute of Dentistry). Phone 0313-5233930.
Hours: Monday–Saturday 10 AM–9 PM, Sunday closed.

## Layout (mirrors the live cPanel site)

- `index.html` — homepage
- `pages/` — about, contact, privacy-policy, disclaimer, services hub
- `pages/services/` — 15 service pages
- `css/style.css` — site stylesheet
- `api/book.php` — booking backend (PHP + MySQL, v4: rate-limited, CORS locked
  to this site). `api/config.php` is NEVER in this repo — it holds the live
  database password and lives only on the server.
- `.htaccess` — HTTPS redirect, security headers, cache rules
- `robots.txt`, `sitemap.xml` — search files

## Notes

- This repo is a TEXT-ONLY mirror of the live site (synced 2026-12-09 from the
  live files). Binary assets (images, videos) are NOT in this repo — they live
  on the server under `assets/`.
- No prices anywhere on the site (standing rule).
- Known issue (2026-12-09): the `.htaccess` in this snapshot has no
  extensionless-URL rewrites, so the extensionless links the site uses
  (/about, /services/root-canal, ...) return 404 live; only the homepage,
  /wp/ and direct /pages/*.html paths work. Fix pending: restore the rewrites.
