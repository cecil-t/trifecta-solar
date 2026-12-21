# Trifecta Solar Ops Tracker

Internal project, service and task tracker for Trifecta Solar. It replaces the Project Tracker and Service Tracker spreadsheets. Google Drive stays the file store; projects and tickets link to their Drive folders.

- **Stack:** PHP 8.3 (no framework), SQLite in WAL mode, Apache, and Docker. There is no JavaScript build step.
- **Portable:** the whole app is this folder plus one database file in `data/`.
- **Hosting:** runs anywhere Docker runs; see [Running it](#running-it).
- **Working on the code:** [CLAUDE.md](CLAUDE.md) has the rules (nothing person- or environment-specific in git, add-only imports, tabs, migrations, checks before pushing).

## Features

- **Sign-in:** email and password (Argon2id, 8+ characters with upper, lower, number and symbol). Logins are per device and never expire; users sign out their own devices, admins can sign out anyone. First-run setup page, admin user management, and My account (initials, password, devices).
- **Dashboard:** phase counts, my Tasks, "My open items" (project steps you own that are actionable now, grouped by project) and a 5-day forecast (Open-Meteo) for the location set in `.env`.
- **Help:** a "?" beside each page's title slides that page's help in from the right (one short page per section and list, plain Markdown in `help/`, listed in `App\Help::TOPICS`); all topics are under the user menu > Help (`/help`).
- **Search:** a box in the top bar finds projects and service tickets together (names, customer, numbers, municipality, ticket problem and address). One match opens it directly; back links return to the results.
- **Sales** (draft, replacing the Master Buildsheet spreadsheet; code and URLs say presales):
  - Opportunities (a customer and a site being quoted): Open, Sold (names the build sheet that sold) or Lost (with an optional reason), with a log. An open opportunity can take a follow-up date and note: more than 30 days out it waits on the On hold tab, and on its date it comes back to Open flagged Follow up. Each has a lead source (self-generated, referral with the referrer searched from the directory or typed, Trifecta lead with how it came in, repeat customer) and an optional in-house handoff from another salesperson.
  - Commission plan (Rates page): commission and self-generated lead bonus tiers, tax-bracket style; a flat referral bonus; the in-house handoff share. Every new build sheet copies the plan; build sheets from before the plan keep the old single-rate math.
  - Any number of build sheets per opportunity, copied to try other designs. A build sheet keeps the prices it was built with; lines whose catalog price changed since, or whose catalog price is older than the stale setting, are flagged, and "Copy at today's prices" makes a repriced copy while the original stays.
  - Build sheet editor: arrays (roof, fixed ground, carport, dual-axis tracker, each with its panel on a sheet with more than one; the install type follows their mounts; tilt drawn, red when steep), catalog lines by category with automatic per-watt and per-module quantities (counting only the arrays an item fits), extended warranty switch, a price override on any catalog line (pencil beside the unit price; needs a reason; boxed in yellow and logged), markup in 0.5% steps that can't go below the floor on the Rates page, created and updated dates, custom lines, labor priced per watt or total (with man-hours), extras without markup, contingency rules with a cap, a minimum and an override that needs a reason, tax exempt (major equipment only; BOS always taxed), deposit by class and size, payment schedule, warranty summary to copy, and cost, retail, margin and $/W figures that update as you type (`App\Pricing`). Commission is solved into the price exactly on the price less pass-through items and extras (`App\Commission`); the self-generated (net-new customers only) or referral bonus comes out of margin; the salesperson's total and any handoff split show beside the margin.
  - Trench builder on the build sheet (`App\Trench`): trench segments (open trench, linear bore or customer trench, each drawn to scale) and the AC, DC and comms circuits that run through them. Wire is sized for ampacity and voltage drop and conduit for fill from NEC tables (aluminum past a size set on the Rates page), then priced from the "Trench builder" parts in the catalog: mobilization once per job (trench inspections are in permitting), digging or boring per foot, conduit, wire per conductor foot, pull labor and terminations. A build sheet keeps the trench settings and part prices it was priced with.
  - Savings (`App\Savings`) on every build sheet, from the production estimate, the opportunity's OpenEI rate and use, and the price: Pennsylvania net metering month by month (customer charge always billed, excess banked as kWh credit, credit left at May 31 paid at the Price to Compare), SRECs, degradation and rate escalation over the analysis period, payback, discounted payback, net present value, total return and IRR. Assumptions default from the Rates page and can change per build sheet; incentives (rebates, grants, tax credits) per build sheet. Monthly use is the bill's 12 months, or the yearly use spread by a typical monthly profile (NREL End-Use Load Profiles: residential non-electric heat, residential electric heat, small commercial).
  - Site layout (`/presales/{id}/designs/{designId}/layout`, desktop): arrays of panels drawn on Google satellite tiles (Map Tiles API, passed through the server and never stored). Drag a box and it fills with panels at the module's size (Length and Width on catalog modules), with the panel and row gaps from the Rates page, shortened up the slope by the pitch as seen from above. Select, move, turn, flip, duplicate, add or remove panels, undo; right-drag pans with any tool. Roof, ground and tracker arrays (named Roof array 1, Tracker 1 and so on); trackers are drawn flat with a dashed red circle for the space they sweep. Roof data asks the Solar API for the roof faces of the building in the middle of the map and shows them as numbered outlines (the area Google fits panels on); a box started on a face lines up with it and takes its pitch. Measurements read along the slope of the array or face under them (or one picked), rounded down to the inch, and can be moved and edited. Each array can use any module on the build sheet (production needs them all to be the same SAM model, e.g. domestic-content and standard versions of one panel), and carries its roof material and shading. Array names must be unique (duplicates show red and stop the save); each array shows its perimeter as a tape measure around it would read (gaps included, rounded up, for critter guard), and the build sheet's Arrays section totals them. Roof faces from several buildings are kept together. Measurements stretched by the slope show yellow, flat ones blue. Once a layout has panels it is the master: saving it updates the build sheet's arrays (read-only there), removes typed arrays, sets each module line's count to what is drawn with it, and reprices. A new layout looks up Google's roof faces once at the map point; faces can be hidden. The build sheet's Site layout, Proposal and Summary links save unsaved changes first, and folded sections are remembered per build sheet in the browser. The proposal's System Summary shows the layout on the satellite view, framed on the arrays, or on a saved proposal view: Proposal view shows a dashed frame the shape of the proposal's picture, the map is dragged and zoomed under it, and Save proposal view stores just that framing (Automatic view clears it); the proposal warns when panels fall outside it. Under the panel totals, a live rough production estimate and offset of the opportunity's yearly use update as panels are drawn (`App\YieldEstimate`): PVWatts v8 kWh per kW DC on a grid of tilts and azimuths per mount (made once per site, about 6 seconds a mount, cached next to the weather file), times each array's kW and shading, scaled to the build sheet's production model by its saved production run (or a check run of the build sheet as it stands, when it has what production needs).
  - Savings count depreciation for commercial and farm customers (a build sheet can turn it on or off): federal bonus or 5-year MACRS on the price less half the tax credits, and state 5-year MACRS on the price, at tax rates from the Rates page. The proposal adds it to the Return on Investment and two columns on the projection.
  - Customer proposal (`/presales/{id}/designs/{designId}/proposal` shows the PDF from `/proposal/pdf`, made by WeasyPrint, under a toolbar with what to fix before sending): cover with cover letter, System Summary, System Performance (both production models, monthly chart, arrays with compass and pitch drawings, assumptions), Electric Bill Savings, Return on Investment, the 30-year projection, Price and Payments (incentives, an optional financing estimate, the payment schedule), Next Steps, Clarifications and the Terms & Conditions with signature lines. A build sheet gets a proposal number (year and 4 digits) the first time its proposal opens; valid-until defaults from the Rates page and a salesperson can set it up to a limit; one customer notes field; an admin-only production guarantee (a percent of the PVWatts estimate). The Clarifications and terms are versioned blocks with conditions (in-house or SolarInsure warranty, guarantee, battery, residential or not) on Sales > Proposal terms (admins edit; `bin/console import:terms` adds the first set).
  - Website quote requests: `bin/console website:poll` (cron every 15 minutes; weekdays 8 AM to 6 PM, weekends once at noon) reads new entries from the company website's Gravity Forms form. Each waits as Pending at the top of Sales with the form answers, what the bill reader found in an uploaded bill, and existing customers it may match; Create opportunity opens the New opportunity form filled from it, Dismiss takes it off the list.
  - Read a bill: the opportunity form takes a bill (PDF or photos, HEIC included) and fills the utility bill fields from it with the Claude API. Bills are never stored; About > Website and AI (admins) sets the model, shows each call's cost and has a test.
  - Who sees what: a salesperson (Users: Sales) sees only the opportunities they are the salesperson on or created; admins see all and reassign the salesperson; other users don't see Sales. Everyone can view the catalog; admins and salespeople edit it; only admins edit the buildsheet rates.
  - Catalog (Lists): internal cost per item with shipping, per-line adder, minimum, tax class, specs, warranty, price date and source; stale prices flagged; Confirm price dates a checked price. An item can be pass-through (added after markup, no commission, no tax) and can pay the salesperson (site visit, REAP grant paperwork). An item can also be added to every new build sheet at quantity 1. Admins and users marked Sales edit it.
  - Sales commissions (Lists, and the Sales page): one record per sold job, set up from the project (filled from its sold opportunity and build sheet), with what each person is owed after any handoff split, payments and adjustments with a reason, referral bonuses to pay and W-9s. Closing the project's "Pay sales commission" closeout step (or Mark paid) pays every balance; reopening the step takes it back. Admins manage; salespeople see their own.
  - Draws against commission (Sales commissions): a salesperson can be paid a set draw every payroll instead of each commission as it comes due. A schedule writes a draw line per payroll date (amount changes from a date on, stops after a payroll; lines can be edited or removed for a skipped payroll), plus an optional opening balance for draws paid before the tracker. Advance = draws paid less commission covered by draws; it rides on his pipeline (sold jobs not due yet) and is flagged past a set share of it. True-up applies the advance to his due jobs oldest first and can record the catch-up still owed. Mark paid and the "Pay sales commission" step take a draw rep's balance from his advance first. Commission comes due at Closeout or, by setting, once every payment step on the project is done; a job paid before it is due shows "Paid in advance".
- **Projects:**
  - List with phase tabs (Active = Pre-Install, Installation and Closeout; Clear to install; On hold; Completed; Cancelled; All), salesperson filter (remembered per user) and search. Completed and Cancelled fold earlier years under a header.
  - Create and edit, with customer and municipality added inline; module, inverter and battery lines with computed DC/AC kW, ratio and $/W, plus how the inverter gets internet.
  - Township and county lookup from the site address (US Census geocoder; OpenStreetMap finds the point when the Census can't match a rural address). New project fills Municipality as the address is typed and the user can override it. Edit runs a one-time check of a saved address and flags a mismatch until someone picks the lookup's municipality or keeps theirs. Lookups are cached by address.
  - Roof faces for rooftop installs (name, material, azimuth, tilt in degrees or pitch, panels per face), shown as Roof details under System with a warning when the faces don't add up to the panel count.
  - Project page: Notes (one free-text block, saved with who and when; a save never overwrites someone else's newer save), Tasks and the latest comment side by side.
  - Print summary (`/projects/{id}/summary`): a printable sheet for the designer at kickoff with customer and contacts, site and jurisdiction, system, contract basics, equipment, roof faces and Notes, but no phases, steps or dates. The contract price shows unless "Hide contract price" is clicked.
  - Steps copied from an admin-editable template (task + sub-task, gates, reference # labels, default owners), edited inline (needed / target / done / ref # / owner / note), plus custom steps, duplicates and add-from-template.
  - Customer updates: template items can carry a notify rule (task complete, item completed, target date set or changed, or answered Yes), marked with a red dot. When one happens, a line is queued on the project; lines collect in a Notify customer card (project page, dashboard, a Projects tab) until someone marks them Customer notified or Not notified. Uncleared lines are withdrawn if what raised them is undone. A new or changed rule never raises lines for what already happened.
  - Status: Installation when install starts, Closeout at PTO, Completed when closeout and payments are resolved. "Clear to install" once the building permit and interconnection approval are in.
- **Service:** a new ticket starts from one search (project, monitoring system, customer or address); a project fills in the customer, site, monitoring system, warranty and a suggested coverage. Visits are one trip each: a future date schedules a visit, confirmed after the trip with crew, man-hours and parts. Mark work complete closes Warranty and Closeout tickets; Billable and SolarInsure wait under Ready to invoice until marked invoiced. Tabs for Open, Ready to invoice, Closed and All. Photos and PDFs added from a ticket (phone camera or files, one upload a file) go straight to the ticket's Google Drive folder, made on the first upload as "S26031 Customer - Town" in the service folder; photos land in a "Photos <date> <name>" folder for the day and uploader, and HEIC photos become full-size JPEGs. Nothing is kept on the server.
- **Tasks:** one-off to-dos assigned to a person, optionally linked to a project or service ticket, with due dates and comments.
- **Reports** (each prints on its own): Sales, Projection, Project time, Service and Opportunities. Opportunities shows the sales pipeline by salesperson (an opportunity counts once: its sold build sheet, otherwise the average of its build sheets), every contingency and line price override with its reason, opportunities going cold (no edits, build sheet saves or log notes in 30 days) and lost reasons. Salespeople see only their own.
- **Monitor:** every inverter brand's systems on one page (SolarEdge, APsystems and Growatt APIs; Enphase and SMA portal sign-ins): fleet tiles, a table per manufacturer, a 13-month production chart and an Issues list with an Open ticket button that starts a service ticket filled in from the system (alert, size, portal link, and the project or customer it matches). The `monitor:poll` collector (cron, every 15 minutes) stores the data; the page only reads it. Display links (admins, under Lists) open the page on an office screen without the menus and without signing in.
- **Google Drive** (About > Google Drive, admins): the app signs in as a Google Cloud service account (key in `.env` as `GOOGLE_DRIVE_KEY`, the JSON key base64 encoded) that is a Content manager on the shared drive. Folder settings: service folder, service archive, project archive. With auto archive on, a closed ticket's folder moves to service archive / year (the year in its number) as it closes, and `bin/console drive:archive` (cron daily; `--dry-run` previews) moves closed tickets' and completed projects' folders that aren't there yet. Folders in another shared drive, links that aren't folders and legacy records are left in place.
- **Lists:** customers and contacts (anyone), third-party directory (admins), municipalities unique per county (anyone adds; admins set the usual zoning, plan review and inspection providers), task template (admins), users with display links for office screens (admins). Update check (`bin/console updates:check`, cron daily, checks weekly): newer SAM, PySAM, WeasyPrint, pillow-heif, NSRDB typical year, Claude model and PHP show as a card at the top of About with what upgrading involves, and a red dot on admins' avatar and on About in its menu; each can be hidden until its next version. Admin pages linked from About, beside the outside services they check: Monitor APIs, Website and AI, Proposal APIs (admins: a test for each service the proposal system will use: Google geocoding, Solar API roof faces and an aerial image for an address; NSRDB typical-year weather for a point, cached per grid cell in `data/solar/`, with SAM's example system run on it; OpenEI utility rates at a point with SAM's bill for one; a rate history check (every OpenEI version of a place's rates billed by SAM at the same use, with the 3 and 5 year yearly change and any sell rate); a check that SAM, the System Advisor Model built into the Docker image, is installed and runs, also `bin/console sam:check`; and a test PDF from WeasyPrint, also in the image), and Reference jobs under it (admins: built, monitored systems with their signed proposal's estimate, run through SAM's detailed model and PVWatts v8 on NSRDB weather and compared month by month with the proposal and monitored production; added with `bin/console import:reference-jobs`).
- **Activity log:** every tracked field change, event and comment on projects, tickets, tasks and users.
- **About page:** app version (commit read from `.git`), hosting, server, HTTPS certificate and data counts.
- **Operations:** verified backup command, health endpoint (`/health`), installable PWA (needs HTTPS).

## Layout

```
bin/console          CLI (see Console commands below)
docker/              Apache vhost, php.ini, entrypoint
help/                in-app help pages, one Markdown file per topic
migrations/          NNN_name.sql, applied in order, once each
public/              web root (index.php front controller, assets, sw.js; the manifest is served by ManifestController)
src/                 App classes (Auth, Db, Activity, Tasks, Projects, ...) and Controllers/
tools/import/        Python builders that turn the old spreadsheets into import files
views/               PHP templates
data/  backups/      runtime only, git-ignored
import/              import files and per-project data (customer data), git-ignored
```

## Running it

```sh
git clone https://github.com/cecil-t/trifecta-solar.git && cd trifecta-solar
docker compose up -d --build
```

Then open http://localhost:8089 (change the port in `docker-compose.yml`). The first visit opens the setup page, which creates the first admin; add everyone else under **Users**.

- **Data:** the SQLite database lives in the Docker volume `trifecta-data`. Never copy it while the app runs; use the backup command instead.
- **Backups:** `docker exec -u root trifecta-solar php bin/console backup` writes a verified snapshot to `backups/` in the repo folder and keeps the newest 30 (`--keep=N`). Schedule it and copy `backups/` offsite however your host does that.
- **Restore:** stop the container, copy a snapshot over `trifecta.sqlite` in the `trifecta-data` volume (delete any `-wal` / `-shm` files next to it, owner `www-data`), start it again.
- **Updating:** `git pull` in the repo folder. The code is mounted into the container, so it is live at once, and new migrations apply on the next page load. Rebuild (`docker compose up -d --build`) only when `Dockerfile`, `docker-compose.yml` or `docker/` change.
- **Settings:** optional, in `.env` in the repo folder; see `.env.example`. Behind a reverse proxy that handles HTTPS, set `TRUST_PROXY=true`. The dashboard weather needs `WEATHER_PLACE`, `WEATHER_LAT` and `WEATHER_LON`.
- **Phones:** the app installs to a home screen (PWA) when served over HTTPS.
- **Health check:** `GET /health` returns `{"status":"ok",...}`.

## Console commands

```
migrate                                   Apply pending database migrations
backup [--keep=N]                         Snapshot the database into backups/ (verified), prune to N
user:list                                 List users
user:password <email>                     Set a user's password (prompts, input hidden)
import:projects <file.json> [--dry-run]   Add projects (skips project numbers that exist)
import:service <file.json> [--dry-run]    Add service tickets (never changes existing ones)
import:todos <file.json> [--dry-run]      Add Tasks (skips titles already open)
import:updates <file.json> [--dry-run]    Fill blank fields on existing projects (never overwrites)
import:presales <file.json> [--dry-run]   Add Sales catalog items and buildsheet rates (never changes existing ones)
import:terms <file.json> [--new-version] [--dry-run]
                                          Add the proposal terms as a version (only when there are none, unless --new-version)
import:commissions <file.json> [--paid-on=YYYY-MM-DD] [--paid-before=YYYY-MM-DD] [--dry-run]
                                          Add sold jobs from the commission spreadsheets (tools/import/build_commissions.py).
                                          Jobs marked paid (green on the sheet), and with --paid-before those signed before
                                          that date, get a payment for what is owed if none yet, dated --paid-on (default today)
fix:payment-labels [--dry-run]            Name payment milestones the first import left blank
fix:completed-payments [--dry-run]        Mark open payments received on Completed projects
fix:question-defaults [--dry-run]         Fill blank SolarEdge warranty / rebate / VNM answers with No where known
geo:check [--dry-run]                     Township / county lookup for every project address not yet checked; lists mismatches
```

In the container: `docker exec -u root trifecta-solar php bin/console <command>`. Always run `--dry-run` first.
`import:projects` also has `--replace`, which deletes and re-imports projects; it is not used now that live data is edited by hand.

## Rules of the road

- **Never edit a migration that has already been applied anywhere.** Add a new numbered file instead.
- Every save path logs its field changes through `Activity::changes()`. That is the audit trail.
- All timestamps are stored in UTC (ISO-8601) and displayed in Eastern time. Calendar dates are stored as `YYYY-MM-DD` and always displayed with the year.
- Nothing person- or environment-specific in git (the repo is public). Import files, contracts, spreadsheets, backups, `import/overrides.json` and `.env` stay out of the repo.

## Local development (without Docker)

```sh
php bin/console migrate
php -S localhost:8089 -t public public/index.php
```

Then open http://localhost:8089. `DB_PATH=/path/to/copy.sqlite` points it at a copy of a backup.
