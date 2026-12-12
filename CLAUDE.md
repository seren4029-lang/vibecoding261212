# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project state

Pre-implementation. The repo currently holds only `PRD.md` (Korean, the source of truth for scope), `images/` (web-ready assets), and `.gitignore`. No code, build system, linter, or tests exist yet, so there are no build/test commands to record. Update this file once the first code lands.

The product is a feature add-on for the "호그와트 호텔" site: a guestbook with AI replies, lodging reservations without accounts, and a single-admin screen. Read `PRD.md` before building anything; it defines the data model, limits, and acceptance criteria.

## Planned architecture (from PRD.md)

- Static HTML + vanilla JS pages (`guestbook.html`, `reserve.html`, `admin.html`) call PHP JSON endpoints in `api/` via `fetch`. Exactly three PHP files are planned: `guestbook.php`, `reservations.php`, `admin.php`.
- PostgreSQL with three tables: `guestbook`, `reservations`, `settings` (key/value, holds the chosen AI model and the 도비 system prompt). Tables are meant to be auto-created on first request so deployment needs no manual SQL.
- AI replies ("도비", a house-elf concierge) go through OpenRouter. Models are tried in order: `nvidia/nemotron-3-ultra-550b-a55b:free` (default, admin-changeable), then `google/gemma-4-31b-it:free`, then `google/gemma-4-26b-a4b-it:free`. If all fail, the guestbook post is still saved with no reply and the admin can regenerate it.
- Four lodgings map 1:1 to house images: 그리핀도르, 레번클로, 슬리데린, 후플푸프. Reservations are keyed by a random reservation code plus phone number (no login); statuses are 접수 / 확정 / 취소.
- Deployment target is Cafe24 AI Space; check its PHP version, `pdo_pgsql` availability, and how it sets environment variables before relying on them.

## Hard constraints

- Out of scope: sign-up, visitor login, payments. Do not add them.
- Secrets live only in environment variables: `OPENROUTER_API_KEY`, `ADMIN_PASSWORD`, `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`. The repo is pushed to GitHub, so commit only a name-only `.env.example`.
- Admin APIs must return 401 without a valid session; compare the admin password with `hash_equals`. Reservation lookup and cancel require both code and phone, and errors must not reveal which one was wrong.
- UI must work at 360 / 768 / 1280px widths, in Korean, with dates in KST.

## Assets

- Use `images/` (1600×900 downsized copies) in the site. `이미지/` holds multi-MB originals and is git-ignored; never reference it from site code.
- `images/2.png`–`5.png` have transparent backgrounds (furniture cutouts) and must stay PNG. The rest are JPG.
- `이미지/code_artifact.html` is an older cafe-studio page whose dark-academia palette (`#0f0d0b`, `#d4af37`, `#f3ead8`) and fonts (Cinzel, Noto Serif KR, Inter) can be reused for visual consistency.
- `해솔마을.txt` is an untracked prompt template, not project content; leave it out of commits.

## Git

`origin` is `https://github.com/seren4029-lang/vibecoding261212.git`, branch `main`. The user has asked that newly created work be pushed there.
