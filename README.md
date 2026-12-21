# Oral and Dental Care — oralanddentalcare.pk

Complete live-site mirror synced from https://oralanddentalcare.pk/ on 2026-12-21.
Upload everything in this repo to any Apache/LiteSpeed host's public root and the
site works as-is — no sitemap, robots, llms.txt or 404 page needs to be recreated.

## What's inside
- `index.html` — homepage (mobile 94 / desktop 100 Lighthouse, 2026-12-21)
- `pages/` — About, Contact, Privacy Policy, Disclaimer, Services + 15 service pages
  in `pages/services/` (21 pages total with the homepage)
- `css/` — `home.css` (homepage), `style.css` (inner pages), `static-page.css`
- `assets/images/`, `assets/media/` (optimized videos + posters), `assets/fonts/`
  (self-hosted DM Sans + Playfair Display)
- `robots.txt`, `sitemap.xml` (21 URLs), `llms.txt`, `404.html`, `favicon.ico`,
  `manifest.json`
- `.htaccess` — HTTPS, security headers, caching, clean URLs
  (`/about` → `pages/about.html`), custom 404. Public-safe, no secrets.
- `api/book.php` — booking form backend (PHP + MySQL + Google Sheet webhook).
  JavaScript is inline in the HTML; there is no separate JS folder.

## Redeploy checklist (new host)
1. Upload all files to the domain root. Set HTML/CSS/images to 0644 if the host
   extracts zips as 0660 (LiteSpeed 403 fix); keep PHP at 0660/0644 per host.
2. Create `api/config.php` from `api/config.example.php` with the new host's
   database details and Sheet webhook. **Never commit `api/config.php`** — it is
   in `.gitignore`. No passwords or secrets are stored in this repo.
3. Create the MySQL database/table the booking API expects on the new host.
4. Point DNS, enable HTTPS, purge Cloudflare cache if used.
5. Blog: the live blog is WordPress at `/wp/` and is **not** in this repo
   (untouched by this sync). Migrate it separately with a WordPress backup
   plugin if the blog moves hosts; the static site links to `/wp`.

## Clinic facts (keep everywhere)
- Oral and Dental Care, District Jail Road, Jinnah Town, Multan — beside
  Nishtar Institute of Dentistry
- Phone / WhatsApp: 0313-5233930 · Mon–Sat 10 AM–9 PM, Sunday closed
- Doctors: Shamshad Bhutta, Dr. Kalsoom Nasir, Prof. Dr. Athar Khan
- No prices anywhere on the site.
- Credit: Shamshad Bhutta. Website by Fahad.
