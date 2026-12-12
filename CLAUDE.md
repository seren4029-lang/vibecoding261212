# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project state

Steps 1–4 of `STEPS.md` (skeleton, features, design, review) are done locally. Nothing has been deployed to Cafe24 yet; `NOTES.md` has the pre-deploy checklist and the list of what was never verified. `PRD.md` (Korean) is the source of truth for scope; `NOTES.md` records decisions made beyond the PRD, what was verified, and what was not (real OpenRouter calls and the Cafe24 environment have never been tried).

The product is a feature add-on for the "호그와트 호텔" site: guestbook with AI replies, account-free lodging reservations, single-admin screen. The existing hotel main page is not in this repo.

## Commands

No build, lint, or test suite. PHP 7.3+ and PostgreSQL with `pdo_pgsql`, `curl`, `mbstring` are required. To run locally, export the env vars listed below (a throwaway local Postgres is fine; tables are auto-created on first request) and serve the repo root:

```bash
php -S 127.0.0.1:8099 -t .
```

```bash
for f in api/*.php; do php -l "$f"; done
```

Set `OPENROUTER_URL` to point AI calls at a local mock instead of openrouter.ai; without `OPENROUTER_API_KEY` the AI call fails fast and posts are saved with no reply. macOS Postgres needs `LC_ALL=en_US.UTF-8` to start.

## Architecture

- Static pages (`guestbook.html`, `reserve.html`, `admin.html`) share one stylesheet, `css/style.css` (design tokens in `:root`; mobile-first with breakpoints at 640/860/900/1100px), each embed their own script, and share `js/common.js` (`HH.h` DOM builder, `HH.api` fetch wrapper). User-supplied text must only ever go in via `textContent`/`h()`, never `innerHTML`.
- `api/guestbook.php`, `api/reservations.php`, `api/admin.php` are JSON endpoints; all shared logic lives in `api/_common.php`: env access, PDO + `ensure_schema()` (auto-creates the three tables), house/room constants (`HOUSES`: room counts, max guests, motto/description copy, and accent color are placeholder values that the reservation API sends to the page), AI reply generation, reservation helpers.
- AI replies: `generate_dobby_reply()` tries the admin-chosen model first, then the rest of `AI_MODELS`, within a 45s total budget (20s per call). All three models are reasoning models, so `openrouter_chat()` asks for `reasoning: {effort: low, exclude: true}` and `max_tokens` 1000 to avoid empty replies, and retries once without the option if the server answers HTTP 400. The guestbook row is inserted before the AI call so a failure never loses the post. Settings (`ai_model`, `dobby_prompt`) and admin login-failure counters live in the `settings` table.
- Reservations: availability is checked by counting overlapping non-cancelled rows against the house's room count under a per-room `pg_advisory_xact_lock`. Guests identify a reservation by code + phone (digits only, stored normalized); lookup/cancel failures must stay indistinguishable. Abuse limits: 5 reservations per IP per hour (`RESERVATION_RATE_LIMIT`, via `reservations.ip_hash`), 3 active per phone, guestbook 3/min per IP. Request bodies over 64KB (`MAX_BODY_BYTES`) get 413. `ensure_schema()` also adds the `ip_hash` columns to tables created by earlier versions.
- Admin auth is a signed, HttpOnly cookie derived from `ADMIN_PASSWORD` (no server sessions). Admin POSTs must be `application/json`.
- Deployment target is Cafe24 AI Space.

## Hard constraints

- Never deploy or upload the whole repo as the web root: it would expose `.git/`, the `*.md` planning docs, and originals. `NOTES.md` lists exactly which files go to Cafe24 and the pre-deploy checklist. Deployment has not been requested yet; do not do it without being asked.
- Out of scope: sign-up, visitor login, payments. Do not add them.
- Secrets live only in environment variables: `OPENROUTER_API_KEY`, `ADMIN_PASSWORD`, `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`. The repo is pushed to GitHub, so commit only a name-only `.env.example`.
- Admin APIs must return 401 without a valid session; compare the admin password with `hash_equals`. Reservation lookup and cancel require both code and phone, and errors must not reveal which one was wrong.
- UI must work at 360 / 768 / 1280px widths, in Korean, with dates in KST.

## Assets

- Use `images/` in the site: 1600×900 web copies, plus `*-800.jpg` house variants (served via `srcset`) and `hero.jpg` (page banner). `1.jpg`, `cafe.jpg`, `2–5.png` are not used by the site: they stay on disk but are untracked and git-ignored (removed from the repo on request), so don't re-add them. `이미지/` holds multi-MB originals and is git-ignored; never reference it from site code.
- `images/2.png`–`5.png` (local only) have transparent backgrounds (furniture cutouts) and must stay PNG. The rest are JPG.
- `이미지/code_artifact.html` is an older cafe-studio page whose dark-academia palette (`#0f0d0b`, `#d4af37`, `#f3ead8`) and fonts (Cinzel, Noto Serif KR, Inter) can be reused for visual consistency.
- `해솔마을.txt` is an untracked prompt template, not project content; leave it out of commits.

## Git

`origin` is `https://github.com/seren4029-lang/vibecoding261212.git`, branch `main`. The user has asked that newly created work be pushed there.
