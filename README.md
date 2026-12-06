# Palace Financial Management System API

Phases 0 through 8: Laravel 13, PHP 8.4, Laravel Sanctum, Supabase PostgreSQL and React 19. The font stack is Arial, Helvetica, sans-serif.

## GitHub checks and manual publishing

`.github/workflows/ci.yml` runs **PFMS checks / Tests and production build** on pushes, pull requests and manual workflow dispatch. It checks repository exclusions, installs locked dependencies, builds the frontend, runs frontend logic tests, runs the complete Laravel suite and exercises synthetic browser workflows. It has read-only repository permissions and contains no commit, push, deployment or live migration step.

`compose.ci.yaml` supplies disposable PostgreSQL 17 source and recovery databases, PHP 8.4 and synthetic credentials. GitHub needs no repository secrets for these checks. Never add the live Supabase credentials or application encryption key to this workflow. The example CI key is public test-only data. Do not use the CI configuration to host hospital records. The default Compose configuration remains the local application configuration.

For the existing empty `fpms` repository, open Git Bash in this folder. Replace `YOUR_GITHUB_USERNAME` with the account or organization that owns the repository (or copy the HTTPS URL from its GitHub **Code** button):

```bash
cd '/c/Users/EGESSA/Desktop/Palace Financial  Medical Center System'
git status
git add .
git diff --cached --stat
git diff --cached --name-only
```

Review the staged paths: `.env`, runtime files, uploads, backups, workbook data, `vendor` and `node_modules` should be absent. Then run:

```bash
git commit -m "Prepare PFMS application and CI checks"
git branch -M main
git remote add origin https://github.com/YOUR_GITHUB_USERNAME/fpms.git
git push -u origin main
```

The project is already initialized locally; do not initialize another repository inside it. If `origin` already exists when you reach that step, inspect `git remote -v` before changing anything. If Git requests your author identity, set your own name and GitHub email with repository-local `git config user.name` and `git config user.email`, then retry the commit. Authenticate through Git Credential Manager/browser prompts; do not put credentials in the remote URL. Do not force-push.

After pushing, open the repository's **Actions** tab, select **PFMS checks**, and inspect **Tests and production build**. The workflow file creates the workflow automatically; no separate online YAML creation is needed. If Actions are disabled, enable them in repository settings and allow the official `actions/checkout` and `actions/setup-node` actions. A green check verifies the pushed commit; it does not publish a website. Deployment remains a separate manual step in the next phase. Private-repository Actions usage is subject to the account's included allowance.

Local validation for this preparation: 183 Laravel tests passed (1,436 assertions), seven frontend logic tests passed, Composer validation passed and the production frontend build passed. Workflow YAML and the CI Compose configuration parsed successfully. The GitHub-hosted run can only be confirmed after your manual push.

## Phase 2 deployment preparation: free public demonstration

The hosted demonstration uses the existing Supabase database. Every approved financial write is real. `Dockerfile.render` builds React and Laravel into one Apache/PHP 8.4 image with a supervised mail queue worker. `render.yaml` selects Render Free in Frankfurt, `main`, `/up` health checks and automatic deployment **off**. Local Docker configuration is unchanged. The image does not copy `.env`, cached configuration, private storage or database exports, and startup never migrates, seeds or resets the database.

Uploads and all file exports/downloads are explicitly deferred for the hosted demo, as requested. `HOSTED_ARTIFACTS_ENABLED=false` hides those actions and rejects their API routes; on-screen reports, charts and ordinary records remain available. Original local files are not deleted or uploaded. Do not turn this flag on until persistent private storage and access to existing artifacts are configured.

The demo container intentionally does not run the scheduler: scheduled backups, restore verification, monitoring scans and retention jobs are not provided by this free host. Existing local schedules remain local. The queue worker runs only while the free web service is awake. Sleeping/restarting services, email-provider quotas and cold starts mean this configuration does not guarantee four-second responses or scheduled recovery. Live backup verification remains pending. The public `/deployment-status` endpoint discloses only a validated Git commit ID, not account/configuration data.

### 1. Set up OTP email

Create a free [Brevo account](https://www.brevo.com/). Add and verify a sender through **Settings → Senders, Domains & IPs → Senders**; use an email address you control and the display name **Palace Medical Centre**. Complete any provider activation requirements. Under **SMTP & API → SMTP**, copy the SMTP login and generate an SMTP key. Use the SMTP key, not your Brevo account password or an API key.

The prepared configuration uses `smtp-relay.brevo.com`, port `2525`, scheme `smtp` and mandatory STARTTLS (`MAIL_REQUIRE_TLS=true`). Brevo supports port 2525; Render Free blocks 25/465/587. Brevo's free allowance is 300 email sends/day, subject to account verification and provider terms. A custom sender domain may require DNS verification; follow Brevo's instructions. Inbox delivery must still be verified after deployment. References: [sender setup](https://help.brevo.com/hc/en-us/articles/208836149-Create-a-new-sender-From-name-and-From-email), [SMTP troubleshooting](https://help.brevo.com/hc/en-us/articles/115000188150-Troubleshooting-Issues-with-Brevo-SMTP), [free allowance](https://help.brevo.com/hc/en-us/articles/208580669-FAQs-What-are-the-limits-of-the-Free-plan), [Render limits](https://render.com/docs/free).

### 2. Push the prepared configuration manually

```bash
git status
git add .
git diff --cached --stat
git commit -m "Prepare free public demo and manual deployment checks"
git push origin main
```

Wait for both **Tests and production build** and **Public hosting image** under **PFMS checks** to pass. The latter builds the exact deployment container without runtime secrets. Neither job deploys it.

### 3. Configure Render

Sign in to Render with GitHub, grant access to `Egessa17/FPMS`, and choose **New → Web Service**, using that repository. Set runtime **Docker**, branch **main**, Dockerfile **Dockerfile.render**, region **Frankfurt**, instance **Free**, health path **/up**, and **Auto-Deploy: Off**. Leave Docker command overrides empty. `render.yaml` is also provided as a Blueprint alternative. Review the Free selection before proceeding; do not add paid workers, disks or cron services.

Enter these values privately in Render's environment form. Copy secrets from the existing local `.env`; do not regenerate the application key:

| Variable | Value |
| --- | --- |
| `APP_ENV` / `APP_DEBUG` | `production` / `false` |
| `APP_URL` | Exact public `https://...onrender.com` origin for this service |
| `APP_KEY` | **Existing local APP_KEY**, including `base64:`; required for existing encrypted records |
| `TRUST_RENDER_PROXY` | `true` (only on Render, where direct container access is not public) |
| `HOSTED_ARTIFACTS_ENABLED` | `false` |
| `DB_HOST`, `DB_USERNAME`, `DB_PASSWORD` | Existing Supabase session-pooler connection values |
| `DB_PORT`, `DB_DATABASE`, `DB_SSLMODE` | `5432`, `postgres`, `require` |
| `CACHE_STORE`, `SESSION_DRIVER`, `QUEUE_CONNECTION` | `file`, `file`, `database` |
| `LOG_CHANNEL`, `LOG_LEVEL` | `stderr`, `warning` |
| `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_SCHEME` | `smtp`, `smtp-relay.brevo.com`, `2525`, `smtp` |
| `MAIL_REQUIRE_TLS` | `true` |
| `MAIL_USERNAME`, `MAIL_PASSWORD` | Brevo SMTP login and generated SMTP key |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | Verified sender email; `Palace Medical Centre` |

Do not paste these secrets in chat, commit them, or add them to the CI workflow. Do not use the transaction pooler on port 6543. No new Supabase project or database is needed. Render supplies `PORT` and `RENDER_GIT_COMMIT` automatically. If the assigned public hostname differs from the chosen name, update `APP_URL` to match it.

**Clicking Create Web Service / Apply Blueprint starts the initial deployment.** Treat that click as the manual Phase 3 deployment decision, after CI passes and the environment values are reviewed. Phase 2 preparation does not require clicking it. After creation, confirm Auto-Deploy remains Off.

### 4. Configure later manual deployments

After the service exists, create a Render API key with service-read, deployment-create and deployment-read permissions for this service, if scoped keys are available. In **GitHub → Settings → Secrets and variables → Actions**, add:

| Type | Name | Value |
| --- | --- | --- |
| Secret | `RENDER_API_KEY` | Render API key (not a deploy-hook URL) |
| Variable | `RENDER_SERVICE_ID` | Service ID beginning `srv-` from Render |
| Variable | `DEMO_URL` | Exact HTTPS origin, without a path or trailing query |

Only when you choose to publish, open **Actions → Deploy demo manually → Run workflow**, select **main**, tick the confirmation and run it. The script requires successful CI for that exact commit, confirms the service targets this repository/main with auto-deploy off, requests that commit, waits for Render, then checks the public commit, frontend and database connectivity. Failed checks fail the workflow; they do not automatically roll back database changes or retry deployments. Check Render if a run is interrupted after a deployment was requested.

Post-deployment login/OTP and role checks remain manual and must use authorized accounts. No automated financial transactions are performed against Supabase. Keep the CI and Render service available for reviewing logs with secrets masked; never paste OTPs or environment dumps into issue reports.

Phase 2 local validation: the public hosting image built and started successfully with synthetic configuration and the isolated test database. Root/liveness returned 200, the public revision matched, database health was connected, proxy-forwarded HTTPS assets were correct, demo file restrictions were advertised, and Apache plus the queue worker ran. Seventeen affected Laravel tests passed; the expanded three hosting tests passed again with 18 assertions. Eleven frontend/deployment logic tests and seven browser tests passed. Brevo's port 2525 completed a verified TLS 1.3 handshake without credentials or sending mail. Actual provider account activation, OTP delivery, Render deployment and live-database performance remain to be verified in Phase 3.

## Phase 8: React application

Open http://localhost:8018 with the Docker application running. The interface uses PMC's supplied original logo (`public/pmc-logo.png`) in navigation and as the favicon, with blue navigation and green action buttons. The logo is copied unchanged; the interface palette is sampled visually from the supplied artwork, not an official colour specification.

```powershell
npm ci
npm run build
docker compose up -d app worker mailpit scheduler
```

The same-origin React application uses the existing `/api/v1` Laravel endpoints. No Supabase credentials are exposed to the browser. Authentication covers first-time setup, email OTP, password replacement, resend cooldown and expired sessions. Tokens stay in memory: refreshing or closing the page requires signing in again. Mailpit at http://localhost:8025 remains the local inbox. Real SMTP is still a hosting prerequisite.

Administrator workspaces cover shift rosters, fractional service/medicine entry, reconciliation, corrections, requisitions, payments, invoices and attachments, staff/pay profiles, advances, payroll, Director loans, catalogue prices/history, and report charts/PDF/XLSX downloads. Director workspaces expose financial review and approvals. System Administrators receive user/access management, unlock decisions and technical monitoring without financial workspaces. Laravel permissions remain authoritative.

Forms submit money as decimal strings, preserve reviewed record versions and retain payment idempotency keys for explicit retries. Mutations are never automatically retried. Conflicts require reloading and reviewing the affected record. Requisition voids load the original payment shift automatically; treasury voids use the reviewed shift. Closed shifts still require the approved correction workflow. Signing out clears the local session even if server revocation cannot be confirmed.

The layout adapts to desktop and mobile with keyboard-accessible dialogs, error feedback, searchable reference lists and paginated records. The overview provides role-specific task links; financial figures are available in records and generated reports rather than invented dashboard totals.

New API support: `GET /api/v1/director-loans/directors` returns active Director IDs and names to authorized financial users. Setup lists accept optional `q` (up to 160 characters) for case-insensitive name search. The **Phase 8 - Frontend lookups** Postman folder contains examples; existing phase folders cover all mutations. No Phase 8 database migration is required.

### Frontend verification

```powershell
npm run test:frontend
docker compose exec app php artisan test --compact tests/Feature/FrontendTest.php tests/Feature/SetupTest.php
```

Browser checks use Node's built-in test runner and a dedicated local Chrome debugging process, without additional testing packages. Start a separate headless Chrome profile (PowerShell):

```powershell
Start-Process -WindowStyle Hidden -FilePath 'C:\Program Files\Google\Chrome\Application\chrome.exe' -ArgumentList '--headless=new','--disable-gpu','--no-first-run','--remote-debugging-address=127.0.0.1','--remote-debugging-port=9229',('--user-data-dir="' + (Join-Path $PWD '.runtime/phase8-browser') + '"')
npm run test:browser
```

Browser tests intercept every API call with synthetic fixtures; they exercise the compiled frontend without creating hospital transactions. Screenshots are written only to ignored `.runtime/frontend-previews`. Backend feature tests use the isolated test database configured in `phpunit.xml`. The browser suite covers OTP/setup/reset, role separation, price changes, stale-record errors, payment retries, corrections, logout, mobile layout and logo/favicon loading. Live backup verification remains deferred until hosting as documented under Phase 7.

Validation on 4 December 2026: production build passed; 33 affected Laravel tests passed (220 assertions), seven frontend logic tests passed and six browser tests passed. Desktop and mobile screenshots were visually reviewed. The logo copy matches the original file byte-for-byte. These checks do not claim a live financial acceptance run or production deployment.

### Local performance investigation

On 4 December, the local server was updated to use four PHP development-server workers and OPcache through `config/php-local.ini`. Restart with `docker compose up -d app` to apply the runtime settings. PHP source changes are rechecked every two seconds. This remains a development server, not a production hosting configuration.

Measured root-page response time changed from 15.45 seconds before the restart to 0.68 seconds cold and 0.22 seconds warm afterwards. A real Supabase health request still took 11.13 seconds. Separate trivial database probes took 0.72–2.03 seconds each after a 3.92-second initial connection/query. These are individual local measurements, not a percentile benchmark or a four-second guarantee. Hosting the API close to its database remains necessary to address the measured remote connection bottleneck; no live database migration or hosting switch has been performed.

Reference pickers now request one page at a time instead of eagerly downloading every page. Medicine, staff and department pickers use debounced server search, preserve selected options and expose an explicit load-more action. The updated production build, seven frontend logic tests and seven synthetic browser tests passed. Synthetic test timings are not live database performance measurements.

## Phase 6: reporting and analytics

Financial Administrators and Directors can generate and read reports. Technical System Administrators cannot access reports, charts or export files.

The approved rules are implemented:
- Weeks run Monday-Sunday; fortnights cover 14 days starting on the selected Monday. Months, quarters, January-June / July-December halves and years use calendar boundaries in Africa/Kampala.
- Approved monthly payroll expense (gross earnings plus employer NSSF) is allocated per staff member across calendar days. Daily amounts are truncated to cents and the final day receives the remainder, preserving the exact monthly total without negative rounding adjustments. Daily reports deduct the allocation once. Day/Night reports show operating margin and shared payroll; their net profit is unavailable.
- Only currently closed shifts contribute transactions. Missing, draft, reopened and reconciliation-review shifts, unapproved/missing payroll, future dates and unapproved openings make results provisional. Missing chart observations are gaps, not zero activity.
- Archives preserve encrypted snapshots, criteria and source fingerprints. Source changes mark affected snapshots outdated when read. Refresh creates a new revision in the same family; an unchanged refresh returns the existing revision. Refreshing a superseded revision returns 409. Archived rows and export metadata reject database updates, deletes and truncation.

Reports include revenue by department/service/channel, ordinary and requisition expenses, allocated payroll, P&L, banking/variance, credit and recoveries, hospital-wide closing debt, loan movements/outstanding balances, staff shifts and department revenue while on duty. Recovery is not revenue; financing, advances and payroll settlements are not operating expenses. Unallocated operating costs remain explicit; department contribution is not presented as net profit. Staff department revenue is contextual and must not be summed across staff or interpreted as individual sales.

Comparisons support previous period, same period last year, Day versus Night, and two departments. Weekly/fortnightly prior-year comparisons align to Monday. Growth uses the absolute baseline as denominator and is unavailable for a zero baseline. Seven-day moving averages require seven complete observations. Comparisons inherit provisional status from either period. Hospital-wide balances use all closed shifts through the report date, including when the report selects only Day or Night.

| Endpoint under /api/v1 | Purpose |
| --- | --- |
| POST /reports | Generate and archive a snapshot |
| GET /reports | Paginated archive metadata |
| GET /reports/{report} | Preview snapshot, outdated flag and latest revision ID |
| POST /reports/{report}/refresh | Recompute into a new revision when sources changed |
| GET /reports/{report}/charts/{chart} | PNG: revenue, profit_loss, credit_debt, financing, payment_mix, comparison |
| POST /reports/{report}/exports | Create/cache a private PDF or XLSX export |
| GET /reports/{report}/exports/{export} | Authorized download of the original artifact |

Generate with period (shift, daily, weekly, fortnightly, monthly, quarterly, half_year, annual), date (YYYY-MM-DD), scope (day, night, daily), comparison (none by default), and reason. Department comparison also requires two distinct department_ids. A shift requires Day or Night; Day-versus-Night requires Daily scope. Refresh requires reason; export requires format (pdf/xlsx) and reason. Unknown input fields are rejected.

Dompdf and PhpSpreadsheet produce actual PDF/XLSX files with tables, completeness notes and embedded charts. Excel uses Arial; the Linux PDF renderer embeds Liberation Sans as the Arial-compatible fallback. XLSX values are explicit strings to preserve exact decimals and prevent formula injection. Convert selected amount cells to numbers only within Excel precision limits. Charts use rounded display coordinates; report tables remain authoritative.

Export files are encrypted on the private reports disk with byte length and SHA-256 metadata. Remote resources, JavaScript and PHP execution are disabled in PDF rendering. A newly requested export of an outdated archive carries an OUTDATED warning. Previously downloaded/stored files remain unchanged; download responses expose current status in X-Report-Outdated. Refresh the report for updated figures. Keep the application encryption key backed up securely with the database and private artifacts.

The Docker runtime provides GD, the PDF fallback font and a 512 MB PHP memory ceiling for report rendering. Report generation/refresh/export uses the existing financial transaction lock to keep source snapshots consistent. Large exports temporarily serialize financial writes; a queued export worker is a future scaling option. Catalogue/profile renames do not rewrite historical line/payroll snapshots. No real financial data is generated by the synthetic ReportDemoSeeder, which is restricted to pfms_test.

## Phase 5: director loans and payroll

The four approved recommendations are implemented: approval recognizes gross earnings plus employer NSSF once; payments settle approved balances separately; director loans retain principal-only balances and confirmed openings; payroll components use exact decimal arithmetic with half-up rounding to two decimal places. Daily allowances contribute to gross salary. Medical deductions and salary-advance recoveries are separate inputs.

### Staff pay and statutory calculations

Set a pay profile for each active staff member before creating a monthly run. Profiles require monthly salary, resident/non-resident tax status, primary/secondary employment tax treatment, and explicit NSSF eligibility. An ineligibility reason is required when NSSF does not apply. Profile creation uses version `0`; subsequent updates use the current version. Optional bank name and account number are encrypted in the database, accessible only to financial roles, and excluded from payroll snapshots and payslips. Keeping bank details does not initiate a payment.

The `allowance` input is the total daily allowances earned for the month, not a daily rate. The server adds it to monthly salary before PAYE and NSSF. Each employee's PAYE and employee/employer NSSF is rounded half-up to two decimals, then employee totals are summed. Advances and medical deductions reduce net pay after statutory calculations. A separately entered local-service-tax deduction reduces PAYE chargeable income and net pay; its annual assessment is not automatically calculated. Negative net pay is rejected.

Verified sources: [URA's effective 1 July 2026 notice](https://ura.go.ug/en/changes-to-paye-return-form-following-the-income-tax-amendment-act-2026/), [resident/non-resident and secondary employment PAYE](https://ura.go.ug/en/domestic-taxes/paye-rates/), [employment-income treatment](https://ura.go.ug/en/employment-income/), and [NSSF membership/contributions](https://www.nssfug.org/about-us/membership/). Current resident rates start with a UGX 335,000 tax-free band. NSSF uses 5% employee and 10% employer contributions for eligible staff. Employer NSSF is a hospital cost, not a deduction from employee net pay.

`config/payroll.php` holds dated configurations. `PayrollRateSeeder` appends immutable, audited rate sets, deduplicated by fingerprint. New runs select the latest applicable effective date; each run keeps its rate-set ID. Changing configuration does not rewrite an existing payroll. The supplied baseline supports payroll from July 2025; earlier months require a verified configuration. Rate configuration changes require a reviewed deployment and rerunning the rate seeder.

### Approval, advances and payment

There is one payroll run per month. Creation loads active staff with configured pay profiles. Administrators edit draft/rejected runs; submission locks the lines and preserves a revision. Any other Director can approve or reject once. Rejected runs may be corrected and resubmitted, retaining the earlier submission. Approved payroll is immutable. Concurrent approval attempts produce one decision and one `payroll_expenses` record. Draft, submitted and rejected runs never appear in `GET /payroll-expenses`.

Salary advances are recorded as receivables paid through an editable shift, not salary expenses. Submission reserves requested recoveries against the staff advance balance; approval records the recovery once. Another payroll cannot reuse a reserved or recovered amount. Rejection releases reservations. An advance already allocated by submitted/approved payroll cannot be voided.

Approval does not mean salaries have been paid. Net salary payments are capped per staff member; PAYE, total NSSF and local-service-tax remittances are capped per approved run. Instalments are allowed. Each payment requires a reference, current shift version and UUID idempotency key. Retrying the same key/details returns the original receipt; changing details conflicts. Preserve the key on retry and generate a new key for a new intended movement.

Cash, MTN MoMo, Airtel Money and Airtel Merchant remain available. `bank_transfer` is an optional Phase 5 channel for future use; the hospital currently retains bank details without using transfers. Bank transfers are recorded, not executed by this application. They appear separately in treasury/channel totals and do not change physical cash. No bank-account balance or bank-feed reconciliation is claimed in this phase.

Payments and loan/advance movements live in `treasury_entries`, not ordinary operating expenses. Cash treasury inflows/outflows adjust expected shift cash. Payroll expense reports must read `payroll_expenses` exactly once and must not add payroll settlement payments as another expense. Medical deductions are preserved in payroll and do not automatically change the aggregate patient-debt balance. Submitted payslips are marked PREVIEW; approved payslips download as printable HTML using Arial, Helvetica, sans-serif. A dedicated PDF download is not included here.

### Director loans and corrections

A loan account identifies a Director user and an opening date. A positive opening principal requires another Director's confirmation and creates no new cash receipt; historical cash belongs in the existing cash opening. A zero-opening account is immediately usable. New loan receipts and principal repayments require an editable shift on/after the opening date. No interest is charged. Repayments and corrections cannot make the loan balance negative at any recorded shift.

Mistaken treasury entries can be voided with an audited reason while their original shift is editable. Closed shifts require the Phase 4 unlock and re-close workflow. Original entries remain immutable, and old shift revisions retain their original treasury/void state. A void corrects an entry; it is not a bank reversal. The existing correction workflow propagates resulting cash changes to later shifts. Approved payroll itself cannot be unlocked or edited through the shift-correction workflow.

### Workbook review and API acceptance

The supplied September workbook was reviewed as reference data; it was not imported into live staff/payroll tables. Its September sheet contains 18 staff rows. All 18 saved PAYE amounts match the older resident bands; four saved net-pay values differ from gross minus the displayed statutory and combined deductions. Existing payslip formulas point to July. The private comparison is stored in Git-ignored `storage/app/private/payroll-review/september-comparison.json`. Do not use the workbook's old net amounts as expected current-rate payroll results. Allowances now enter gross, and the mixed Advance/Medical column must be separated during data entry. No real payroll data is present in fixtures or source files.

Use the **Phase 5 - Director loans and payroll** Postman folder. Populate a private environment with real IDs, fresh versions and amounts. It contains 31 examples, including negative technical-role checks. Initial staff-bank/profile fields may be left blank where optional. A real Director account must exist before loan-account creation or approval.

| Endpoint under `/api/v1` | Purpose |
| --- | --- |
| `GET /staff-pay-profiles`, `GET/PUT /staff/{id}/pay-profile` | Financial-role pay and optional bank details |
| `GET /payroll-rates` | Inspect immutable rate configurations |
| `GET/POST /payroll`, `GET /payroll/{id}` | Prepare and inspect monthly runs |
| `PUT/DELETE /payroll/{id}/staff/{staff}` | Edit/remove draft or rejected payroll lines |
| `POST /payroll/{id}/submit` | Lock and submit a revision |
| `POST /payroll/{id}/decision` | Director approval/rejection |
| `GET /payroll/{id}/versions` | Preserved submitted snapshots |
| `GET /payroll/{id}/payslips/{staff}` | Printable preview/approved payslip |
| `GET /payroll-expenses?month=YYYY-MM` | Approved payroll costs only |
| `POST /payroll/{id}/payments` | Net salary or statutory settlement |
| `GET/POST /staff/{id}/advances` | Advance ledger and disbursement |
| `GET/POST /director-loans`, `GET /director-loans/{id}` | Loan accounts and outstanding principal |
| `POST /director-loans/{id}/decision` | Confirm/reject opening principal |
| `POST /director-loans/{id}/entries` | Receipt or repayment |
| `POST /treasury-entries/{id}/void` | Correct a mistaken movement |

System Administrators have no access to these financial endpoints. The migration enables RLS and protects immutable financial histories. `PayrollDemoSeeder` is restricted to the isolated test database. Tests cover dated tax bands, rounding, allowances, separate deductions, approval races, advances, payment caps, loan balances, corrections, bank-detail encryption and optional transfers.

## Phase 4: corrections and approvals

The four approved rules are implemented: historical shift corrections recalculate later carried balances; approved requisitions allow instalments across payment channels; ordinary shift expenses remain available without requisitions; supplier invoices hold details and private PDF/photo attachments.

### Correction workflow

An Administrator requests an unlock with the current shift version, a category, and an optional private explanation. A System Administrator approves or rejects using a predefined decision code. Their response contains only shift identity/date/period, category, workflow status, actor IDs and timestamps; it excludes financial totals and private explanations. Categories are `entry_error`, `missing_entry`, `payment_correction`, `reconciliation_correction`, and `other`. Decision codes are `verified_request`, `insufficient_information`, `duplicate_request`, and `not_authorized`.

Only one correction may be open at a time. While it is open, other shift writes are blocked and later closed summaries are provisional. Correct the reopened shift using the existing entry and reconciliation endpoints, then close it. Re-close appends an immutable revision and posting, recalculates later cash/debt openings, and flags changed closed reconciliations for Administrator review. Old versions remain accessible. Current balances use the latest revision, never a sum of revision postings. A later draft receives updated openings and must explain any variance again. Review acknowledgement records a reason and clears the closed shift's review flag; it does not change its counted cash or banking.

A correction that would make a later debt balance negative rolls back the entire re-close. To resolve it, restore and re-close the currently reopened shift, correct the later recovery through its own unlock, then retry the earlier correction. There is no automatic deletion or cancellation of recorded history.

### Purchasing and invoice workflow

An Administrator submits the department, item, requester name and requested amount. Any other Director can approve or reject once, with an audited reason. Payment requires approval, the current requisition and shift versions, a paid channel, a positive decimal-string amount, and a UUID `idempotency_key`. All instalments together must stay within the approved amount. Each creates exactly one linked shift expense. Retrying the same key and details returns the original receipt, even with stale versions; changing its details returns 409. Generate a new key only for a new intended payment.

An optional invoice on a payment must belong to the requisition; payments also cannot exceed that invoice's total. Invoice details may be edited before the first payment, then are locked. A mistaken payment entry can be voided with an audited reason while its original shift is editable; closed shifts require an approved unlock first. Voiding corrects an entry and is not a bank refund. Original payment and void history remain immutable. Linked expenses cannot be removed through the ordinary expense endpoint.

Attachments accept PDF, JPEG and PNG, at most 2 MiB each and ten per invoice. They are encrypted on the private `invoices` filesystem disk, outside public storage, and served only through authorized downloads. Administrator uploads; Administrator and Director read/download; System Administrator has no access. Preserve the application encryption key and private invoice directory with database backups. The directory uses the existing host-mounted storage; no external storage service or real SMTP is added.

### Phase 4 endpoints and acceptance

All paths below use `/api/v1`. Import the updated Postman collection and use **Phase 4 - Corrections and purchasing** one request at a time. Supply real IDs, freshly read versions, a payment UUID, reasons and invoice details in a private environment. Select a local PDF/photo for the multipart upload. Acceptance writes should use designated test records, not fabricated hospital transactions.

| Endpoint | Purpose |
| --- | --- |
| `POST /shifts/{id}/unlock-requests` | Administrator requests correction |
| `GET /unlock-requests` and `GET /unlock-requests/{id}` | Role-filtered request views |
| `POST /unlock-requests/{id}/decision` | System Administrator approves/rejects |
| `GET /shifts/{id}/revisions` and `GET /shifts/{id}/revisions/{revision}` | Financial roles inspect preserved versions |
| `POST /shifts/{id}/review` | Administrator acknowledges recalculated reconciliation |
| `GET/POST /requisitions`, `GET /requisitions/{id}` | Submit and read requests |
| `POST /requisitions/{id}/decision` | Director decides once |
| `POST /requisitions/{id}/payments` | Administrator records an instalment |
| `POST /requisitions/{id}/payments/{payment}/void` | Administrator corrects a mistaken entry |
| `GET /requisitions/decision-summary?date=YYYY-MM-DD` | Approved/rejected totals for an Africa/Kampala day |
| `GET/POST /invoices`, `GET/PATCH /invoices/{id}` | Supplier invoice details |
| `POST /invoices/{id}/attachments` | Private multipart upload: file, version, reason |
| `GET /invoices/{id}/attachments/{attachment}` | Authorized private download |
| `GET /workflow-notices` | Current user's transactional in-app notifications |

Additional implementation choices: requisition amounts cannot be edited after submission; reject and submit a replacement. Approvals, payments and corrections use database locks plus version checks. Invoice supplier/number uniqueness ignores case. Notifications are in-app, and the end-of-day decision summary is available on demand. These fill workflow gaps in diagrams 05, 07 and 08 using the four approved recommendations. Payroll and reporting remain later phases.

Regression coverage includes simultaneous Director decisions, competing payments, retry idempotency, historical re-close without double counting, downstream balance review and rollback, masked technical access, private attachment access and stale-upload cleanup. `WorkflowDemoSeeder` is restricted to the isolated `pfms_test` database. The Phase 4 migration is forward-only to preserve history; reversal requires a verified backup, not a destructive rollback.

## Phase 3: shift entry and reconciliation

Phase 3 adds approved opening balances, Day/Night draft shifts, duty rosters, service and pharmacy sales, debt recovery, channel-specific expenses, cash counting before banking, bank-deposit references, variance explanations, and close-and-lock. Administrators enter data, Directors approve openings and read summaries, and System Administrators cannot access these financial endpoints. Unlocks and corrections remain Phase 4.

### Confirmed rules and implementation choices

- A night shift belongs to its starting business date in Africa/Kampala. The Administrator supplies that date from the shift book; no future dates are accepted.
- Pharmacy keeps its independent setup and operating hours, but **all daily pharmacy sales are entered as product lines in the Day shift**. They are counted once in revenue. Pharmacy, Radiology, and Dental reject Night sales and roster entries.
- Opening cash and aggregate debt are submitted once by an Administrator and confirmed or rejected by a different Director. No shift can start until approval. Rejected openings may be resubmitted; approved openings cannot be edited.
- There is one hospital-wide draft at a time. Close shifts in chronological order; the next shift inherits the preceding closed shift's retained cash and debt. Missing periods are not invented as zero-activity shifts, and past periods cannot be inserted after later ones close. Period completeness will be handled in Phase 6 reporting.
- Quantities are decimal strings with up to three fractional digits. Each of the five channel quantities must be present, nonnegative, and sum exactly to the line quantity. Every channel amount is rounded half-up to two decimal places; the line total is the sum of those rounded channel amounts. This can differ from rounding quantity × price once.
- Sales retain the service/product name, department, selling unit, catalogue price ID, and actual unit price. A price override requires an audited reason. Editing a line for the same service preserves its original price snapshot unless a new unit price is explicitly supplied.
- Only active services and staff can be added. Closing requires at least one assigned staff member for every department with sales. Existing snapshots remain intact after later staff transfers or catalogue edits.
- Expenses and recoveries accept Cash, MTN MoMo, Airtel Money, or Airtel Merchant. Credit is a sales channel, not an expense or recovery payment channel. Recoveries cannot close the aggregate debt below zero.
- Any cash variance requires an explanation. Banking cannot exceed physically counted cash, and a positive banked amount needs a deposit reference. Zero banking is allowed; retained cash carries forward.
- Every update requires the current shift version and a reason. A stale request returns 409. A repeated close returns 409 and creates no second posting. Closed shifts and their details have database mutation protection, and financial postings are append-only.
- Director notifications are transactional in-app notices through `GET /shift-notices`, pointing to the read-only summary. No new external email delivery is configured.

### Authoritative calculations

```text
channel sale amount = round_half_up(channel quantity × recorded unit price, 2)
gross revenue       = cash + MTN MoMo + Airtel Money + Airtel Merchant + credit
paid revenue        = gross revenue − credit
expected cash       = opening cash + cash sales + cash debt recovered − cash expenses
cash variance       = physically counted cash − expected cash
retained cash       = physically counted cash − banked cash
closing debt        = opening debt + credit given − all debt recovered
```

Pharmacy cash sales are already included in cash sales. Debt recovery is not new revenue; banking is not an expense. Mobile-money net movements are shown separately and do not affect physical cash. The banked amount is entered from the deposit record; the system does not assume that all counted cash must be deposited.

### Phase 3 endpoints

All paths are relative to `/api/v1`. All require an authenticated, active account.

| Method and path | Access and purpose |
| --- | --- |
| `GET /opening-balances` | Administrator/Director: opening submissions and decisions |
| `POST /opening-balances` | Administrator: submit business date, cash, debt, reason |
| `POST /opening-balances/{id}/decision` | Director: approve/reject with version and reason |
| `GET /shifts` | Administrator/Director: paginated shift list; filter status or business_date |
| `POST /shifts` | Administrator: open date + day/night; return existing draft if already open |
| `GET /shifts/{id}` | Administrator/Director: roster, lines, movements, reconciliation and totals |
| `PUT /shifts/{id}/roster` | Administrator: replace draft roster with staff_ids |
| `POST /shifts/{id}/lines` | Administrator: add service or pharmacy sale |
| `PATCH /shifts/{id}/lines/{line}` | Administrator: replace sale inputs; audit old values |
| `DELETE /shifts/{id}/lines/{line}` | Administrator: remove draft line with version and reason |
| `POST /shifts/{id}/movements` | Administrator: add expense or debt_recovery |
| `DELETE /shifts/{id}/movements/{movement}` | Administrator: remove incorrect draft movement; add corrected entry separately |
| `PUT /shifts/{id}/reconciliation` | Administrator: counted cash, banking, deposit reference, variance explanation |
| `POST /shifts/{id}/close` | Administrator: validate, post debt/cash once, freeze summary and lock |
| `GET /shift-notices` | Director: notices addressed to the authenticated Director |

For example, a fractional sale in a draft shift:

```json
{
  "version": 2,
  "service_id": 123,
  "quantity": "1.500",
  "unit_price": "2000.00",
  "splits": {
    "cash": "0.500",
    "mtn_momo": "0.500",
    "airtel_money": "0.000",
    "airtel_merchant": "0.000",
    "credit": "0.500"
  },
  "reason": "Recorded from the shift book"
}
```

IDs above are illustrative. Omit unit_price to use the catalogue price for a new line. Lists accept page and per_page (maximum 100). Unknown request fields are rejected; clients cannot submit authoritative totals or change the business date of an existing shift.

### Phase 3 Postman acceptance

The collection now has separate **Phase 3 - Opening balances (one-time)** and **Phase 3 - Shift entry and reconciliation** folders. Authenticate an Administrator and a separate Director through Phase 1. Set verified opening_date, opening_cash, and opening_debt before the one-time submission; these environment values are deliberately blank. After approval, choose business_date, service_id, and staff_id. The staff member must belong to the department used by the sale.

Walk through a draft, assign staff, add sales, recovery and expenses, then read the summary. Enter cash_counted from a physical count, banked from the actual deposit, bank_reference, and variance_reason when needed. The scripts expose expected_cash for comparison; they never copy it into cash_counted. Close, verify the repeated-close rejection and closed-edit rejection, then use the Director requests to read the summary and notice. All sample amounts in the collection are synthetic examples: do not run them blindly against live records.

### Pharmacy workbook preview and import

The supplied workbook has 1,048 products. The initial preview identified **1,011 eligible products** and **37 records requiring correction**: 33 have zero selling prices and four are inactive with placeholder names. You subsequently authorized adding all records. The full import preserves all workbook names and selling prices, with 1,011 active and the 37 correction entries inactive. No duplicate product codes or names were found. Prices use the workbook Selling Price for its UOM, without pack conversion. Buying prices, stock quantities, reorder levels, manufacturers, prescription flags, and descriptions are excluded from this financial catalogue import; inventory management is outside Phase 3.

Private, Git-ignored review files:

- `storage/app/private/pharmacy-import/catalogue-preview.json`: proposed product records.
- `storage/app/private/pharmacy-import/held-for-review.json`: held records and reasons.
- `storage/app/private/pharmacy-import/summary.json`: counts and file hashes.
- `storage/app/private/pharmacy-import/all-products-approved.json`: the authorized full catalogue, including inactive correction entries.

Validate the authorized full catalogue without database writes:

```powershell
docker compose exec app php artisan pfms:import-pharmacy storage/app/private/pharmacy-import/all-products-approved.json --no-interaction
```

The import command requires `--apply`, an active Administrator's `--actor=<id>`, and `--sha256=<reviewed-file-hash>`. It validates the complete file, then imports resumable batches of 100. Each batch commits product records, initial price history, and encrypted per-product audits together. A failed batch rolls back; previously completed batches remain. Rerun the exact same hash-pinned file to continue: identical products are skipped, and conflicting products stop the run without overwriting edits. A completion audit is written once per file hash after every batch succeeds. Existing prices must be changed through the audited price endpoint. No real data is included in seeders or tests.

The importer temporarily uses emulated prepared statements on its own connection and restores the original setting afterward. The one-off import can use the Supabase transaction-pool endpoint with `docker compose exec -e DB_PORT=6543 app php artisan pfms:import-pharmacy ...`; the app and migrations retain their session-mode connection. Smaller transactions were introduced after repeated session disconnects during the full-file transaction.

### Editing imported medicines

The hospital Administrator and primary day-to-day operator is `michaelegessa`. This account owns financial data entry and medicine catalogue editing. First login uses the supplied temporary password, then requires a new password and email verification. The technical `samuelegessa` account retains its separate System Administrator role; Director approvals remain separate.

The full import is complete on FPMS Supabase: **1,048 products, 1,011 active and 37 inactive**, with **1,048 initial price-history records and 1,048 product audit records**. A read-back comparison found zero differences in names, codes, units, categories, prices, or active status against the authorized file. One completion audit identifies the file hash. The private verification report is `storage/app/private/pharmacy-import/import-verification.json`.

Use the **Pharmacy - Browse and edit imported products** Postman folder with an Administrator token. Find the Pharmacy department ID, list products with `status=all`, select medicine_id, and read the record to capture its current version. Then:

- `PATCH /services/{id}`: correct the name, selling unit or category, supplying version and reason.
- `POST /services/{id}/prices`: submit the new amount as a decimal string with version and reason. The old price stays in history.
- `GET /services/{id}/prices`: read the complete price history.
- `POST /services/{id}/reactivate`: explicitly activate a corrected inactive product. Imported products require a non-placeholder name and a positive selling price.

Inactive products can be edited without making them available for sales. Changing a catalogue price or name does not rewrite existing shift lines or closed financial records. The React editing interface comes in Phase 8; the APIs are ready now.

Synthetic setup fixtures are available through ShiftDemoSeeder only in the isolated testing environment and pfms_test database. Default live seeding does not create openings, shifts, sales, or staff. The provided workbook contains a catalogue, not reconciliation formulas, so reconciliation is verified against the agreed formulas and synthetic worked examples rather than an unavailable shift workbook.

### Phase 3 verification

The current PostgreSQL test suite passed: **104 tests, 801 assertions**. Tests cover all payment channels, fractional half-up rounding, price snapshots after catalogue edits, exact split validation, overflow, inactive records, Day-only departments, approval separation, chronological cash carry-forward, cash variances, duplicate closes, closed-row database protection, ownership of child records, financial-role boundaries, and rollback of postings and notices if auditing fails. Synthetic import tests cover validation, hash checks, idempotent replay, batch rollback on conflicts or audit failures, resumable recovery without duplicate prices or audits, and correction of inactive products without losing price history.

Pint and Git whitespace checks passed. The Postman collection contains **79 requests**, including **19 Phase 3 requests** and **7 pharmacy editing requests**; JSON bodies and scripts were validated. The authorized 1,048-product file passed the import command's read-only validation. Real catalogue files remain ignored by Git.

The Phase 3 migration and permission seeds have been applied to FPMS Supabase. An interrupted first migration attempt remained pending and was retried successfully. Live checks confirmed all public tables have RLS, no public-schema policies, audit protection enabled, and API health reporting a connected database. No opening balances, shifts, sales, or real drug records were created by deployment.

## Phase 2: departments, services, and staff

Administrators can create, edit, deactivate, and reactivate setup records. Directors can read them. System Administrators cannot access the catalogue or staff register. Every mutation and its encrypted audit record commit together. Deactivation preserves records and price history; no DELETE endpoints exist.

Agreed rules:

- Staff contain name, role, and one department, plus generated identifiers and lifecycle metadata. Staff are separate from login accounts. Salary and payroll details are deferred to Phase 5.
- Prices change immediately, with immutable history. Money is submitted and returned as decimal strings; scheduled or backdated prices are rejected.
- Department deactivation is blocked until active services are deactivated and active staff are deactivated or transferred. Reactivate the department before its services or staff.
- Radiology and Dental allow day shifts only. Pharmacy operates independently, 08:00–24:00, without day/night shifts. Other departments must enable at least one shift.

The default seeder creates only Radiology, Dental, and Pharmacy, and preserves existing edits. No workbook data, services, prices, or staff are seeded into Supabase. `SetupDemoSeeder` is restricted to the isolated `testing` environment and `pfms_test` database.

### Phase 2 endpoints

All paths are relative to `/api/v1`. Reads require an Administrator or Director token; writes require an Administrator token.

| Method and path | Purpose |
| --- | --- |
| `GET, POST /departments` | List or create departments |
| `GET, PATCH /departments/{id}` | Read or edit name and shift availability |
| `POST /departments/{id}/deactivate` or `/reactivate` | Change department status |
| `GET, POST /services` | List or create a service with its initial price |
| `GET, PATCH /services/{id}` | Read or rename a service |
| `GET, POST /services/{id}/prices` | Read price history or append an immediate price change |
| `POST /services/{id}/deactivate` or `/reactivate` | Change service status |
| `GET, POST /staff` | List or add staff |
| `GET, PATCH /staff/{id}` | Read or edit name, role, or department |
| `POST /staff/{id}/deactivate` or `/reactivate` | Change staff status |

Lists default to active records; use `status=active|inactive|all`, `page`, and `per_page` (maximum 100). Services and staff also accept `department_id`. Individual reads and price history remain available after deactivation. Department and service codes are immutable; a service remains in its original department.

Updates, price changes, and status changes require the current `version` and a nonempty `reason`. A stale version returns HTTP 409 with `STALE_VERSION`; reload the record before retrying. Unknown fields are rejected. For example:

```http
POST /api/v1/services
Authorization: Bearer <administrator_token>
Content-Type: application/json

{"department_id":1,"code":"CONSULTATION","name":"Consultation","price":"10000.00"}
```

```http
POST /api/v1/services/1/prices
Authorization: Bearer <administrator_token>
Content-Type: application/json

{"amount":"12500.00","version":1,"reason":"Approved catalogue revision"}
```

Use IDs and versions returned by your own requests. Phase 3 transaction lines must retain the selected price ID and financial snapshot, so later catalogue changes cannot rewrite past transactions.

### Phase 2 Postman acceptance

Import `postman/PFMS.postman_collection.json` and `postman/environments/local.example.json`. Authenticate an **Administrator** through Phase 1 first; the initial System Administrator cannot edit setup records. Choose a unique `setup_code` and run the **Phase 2 - Setup** folder in order. It creates synthetic records in the configured database, updates them, confirms blocked department deactivation, deactivates children before their parent, checks retained history, and reactivates in the correct order. Scripts retain IDs and versions. The last three requests need separate Director and System Administrator tokens to verify permissions. These are deliberate acceptance actions, not an automatic live-data import.

Phase 2 verification at completion: **68 tests passed, 490 assertions**, using isolated PostgreSQL. Coverage includes all three roles, exact prices, immutable price history, schedule restrictions, stale writes, staff transfers, lifecycle rules, rollback when audit insertion fails, and RLS on all four new tables. Pint passed. The Phase 2 migration and default seeders were applied to FPMS Supabase; live foundation checks confirmed every public table has RLS, no public-schema policies, and audit mutation protection enabled. Phase 2 added 24 Postman acceptance requests.

## Phase 1: access and authentication

Start the API, local inbox, and email worker:

```powershell
docker compose up -d app mailpit worker
```

- API: `http://localhost:8018/api/v1`
- Local email inbox: `http://localhost:8025`
- Import the updated Postman collection and example environment. Keep actual credentials and tokens in a private local environment; do not export them into source control.

The initial System Administrator username is `samuelegessa`. Use the temporary password supplied in the conversation; it is not stored in documentation or seeders. It expires 24 hours after account creation. First login must replace it and verify an email. The CLI bootstrap command refuses to create a second System Administrator.

For a fresh installation with no System Administrator:

```powershell
docker compose exec app php artisan pfms:bootstrap-admin your_username
```

Enter the temporary password at the hidden prompt. Do not pass it as a command-line argument. Bootstrap creates an audit record, but never records or displays the password.

### Postman walkthrough

1. Set `username` and `password`. Run **1. Password login**. Its script stores `challenge_token`.
2. If `next_step` is `setup`, set `email` and `new_password`, then run **2. First-login setup only**. Use an address you own when configuring real email. During local testing, all outgoing mail is captured in Mailpit.
3. Open Mailpit, copy the newest six-digit code to `otp`, then run **3. Verify OTP**. Successful login stores `token` and the role-specific variable (`system_administrator_token`, `director_token`, or `administrator_token`).
4. Run **Current account**. Password-plus-OTP authentication is now complete.
5. As System Administrator, set `new_user_role` to `administrator` or `director`, and run **Create user**. The response scripts save `user_id`, `target_username`, and `temporary_password`. Copy the target credentials to `username` and `password`, use a distinct email, and repeat first-login setup. The System Administrator token remains in its separate variable.

Do not run every folder automatically: suspension, resets, email approvals, and logout intentionally change access. OTP entry is manual. The negative-check folder requires the corresponding authenticated roles and active/expired challenges described in each request name.

### Agreed access rules

| Rule | Behavior |
| --- | --- |
| OTP | Six digits, valid for ten minutes, usable once; stored as a hash |
| Retry limits | Five wrong passwords or five wrong OTPs lock login for fifteen minutes; failed OTP counts survive new challenges |
| Resend | Sixty-second cooldown, including repeated password logins; a resend invalidates the previous code |
| Permanent password | At least twelve characters, at most 72 bytes; must differ from the temporary/current password and username |
| Temporary password | Expires after 24 hours; no full access until setup/reset is completed |
| Login token | Expires eight hours after issue; no automatic refresh |
| Revocation | Logout revokes its token; regeneration, suspension, reactivation, and approved email changes revoke all target tokens and challenges |
| First login | Temporary password → email and new password → OTP → commit email/password and issue token |
| Password reset | Regenerated temporary password → OTP to registered email → new password → issue token |
| Email change | System Administrator request → another Director's decision → notify old email → verify new email on login |

Email changes preserve the current email until approval. A Director cannot decide their own email change. Conflicting/repeated decisions return 409; an account change after submission makes an approval stale, so reject that request and submit a new one. Self-suspension is blocked. Ordinary user-provisioning endpoints cannot create System Administrators.

### Phase 1 endpoints

All paths below are relative to `/api/v1`.

| Method and path | Access / purpose |
| --- | --- |
| `POST /auth/login` | Username/password; returns a restricted challenge |
| `POST /auth/setup` | First-login email and new password |
| `POST /auth/otp/verify` | Complete OTP verification |
| `POST /auth/otp/resend` | Replace OTP after cooldown |
| `POST /auth/password/reset` | Choose password after reset OTP |
| `GET /auth/me` | Authenticated account metadata |
| `POST /auth/logout` | Revoke current token |
| `GET, POST /users` | System Administrator: list/provision |
| `GET /users/{id}` | System Administrator: account metadata |
| `GET /users/{id}/sessions` | System Administrator: active token metadata, never token secrets |
| `POST /users/{id}/regenerate-password` | System Administrator; reason required |
| `POST /users/{id}/suspend` | System Administrator; reason required |
| `POST /users/{id}/reactivate` | System Administrator; reason required |
| `POST /users/{id}/email-change-requests` | System Administrator; email and reason required |
| `GET /email-change-requests` | System Administrator or Director |
| `POST /email-change-requests/{id}/decision` | Director; approved/rejected and reason required |

Protected requests send `Authorization: Bearer <token>`. A challenge token is never accepted as a login token. No financial data is returned by these endpoints. Requests that change access share a PostgreSQL transaction with their audit records. Access emails are queued transactionally in the same database and encrypted at rest in the queue; the worker must be running. Failed authentication attempts remain audited even when the response is an error.

### Email configuration

Development `.env` uses `MAIL_MAILER=smtp`, `MAIL_SCHEME=smtp`, `MAIL_HOST=mailpit`, and `MAIL_PORT=1025`. Mailpit is exposed only on localhost; it does not deliver to actual recipients. OTP expiry starts at issue time, so a stopped worker may deliver an already expired code.

For live delivery, configure the chosen provider's SMTP host, port, scheme, username, password, and verified sender in `.env`, then restart the app and worker. SMTP credentials have not been configured for production and real external delivery has not been tested. Never use the log mailer for OTPs. No OTP or password is placed in audit records or API responses; temporary passwords appear only in the immediate provisioning/regeneration response.

The account policy settings are in `config/access.php`. Phase 1 was accepted by proceeding to Phase 2.

### Phase 1 verification

The full automated suite passed: **38 tests, 293 assertions**. A separate HTTP smoke test used the disposable PostgreSQL database, the encrypted database queue, a queue worker, and actual SMTP delivery to Mailpit; first-login setup, OTP verification, authenticated account lookup, and logout all passed. The temporary QA services were then stopped. A synthetic message also passed through the live Supabase-backed queue and its worker into Mailpit. The initial System Administrator login was verified to return only the setup step, with no access token. Supabase migrations, role permissions, and RLS checks passed. Composer validation and dependency audit passed.

The Docker development server uses `--no-reload` so environment overrides are preserved. After changing `.env`, restart `app` and `worker`.

## Start the existing workspace

Docker Desktop must be running. The local `.env` is already configured for the FPMS Supabase project. Keep it private and preserve its APP_KEY: audit payload encryption depends on it.

```powershell
docker compose up -d app
```

API base URL: `http://localhost:8018/api/v1`. This is a local development server, not a production deployment.

## Fresh setup

```powershell
Copy-Item .env.example .env
docker compose build app
docker compose run --rm app composer install --no-interaction
docker compose run --rm app php artisan key:generate
```

Edit `.env` with the Supabase direct or **session-mode** pooler credentials from the project's Connect panel. Use port 5432 and `DB_SSLMODE=require`. Phase 0 does not support the transaction pooler on port 6543. Never copy credentials into source, Postman collections, or chat.

```powershell
docker compose run --rm app php artisan migrate --seed
docker compose run --rm app php artisan pfms:foundation-check
docker compose up -d app
```

The seed creates three roles and their permissions, with no demo users and no hospital data. The separate one-time CLI command creates the initial System Administrator. Phase 1 SMTP defaults point to the local test inbox.

Dependencies live in the Docker volume `pfms_vendor` to avoid slow Windows filesystem extraction. The first setup may display an existing-volume warning if dependencies were bootstrapped outside Compose; the volume contains only Composer dependencies.

## Postman acceptance

Import `postman/PFMS.postman_collection.json` and `postman/environments/local.example.json`. Select **PFMS local example**, then run the collection.

| Request | Expected result |
| --- | --- |
| `GET {{base_url}}/api/v1/health` | 200, database connected |
| `GET {{base_url}}/api/v1/not-found` | 404, `NOT_FOUND` |
| `POST {{base_url}}/api/v1/health` | 405, `METHOD_NOT_ALLOWED` |

Successful health response:

```json
{"data":{"status":"ok","database":"connected"}}
```

A database outage returns 503 with `DATABASE_UNAVAILABLE`. API errors consistently contain `error.code`, `error.message`, and `error.details`, without stack traces or connection details. The public health route is limited to 60 requests per minute per IP.

Roles, permissions, RLS, and audit protection are checked with `pfms:foundation-check` and automated tests. There is intentionally no public endpoint exposing access configuration. Phase 1 Postman requests are documented above.

## Automated checks

```powershell
docker compose --profile test up -d --wait test-db restore-test-db
docker compose run --rm app php artisan test --compact
docker compose run --rm app vendor/bin/pint --dirty --format agent
docker compose run --rm app composer validate --strict
docker compose run --rm app composer audit
```

Tests force the isolated `test-db` PostgreSQL service, database `pfms_test`, and synthetic credentials from `phpunit.xml`. Keep `TEST_DB_PASSWORD` at its example value for this disposable, unexposed test database. Tests do not run against Supabase. The database is temporary and is discarded when its container is removed.

Coverage includes decimal arithmetic and overflow, role separation, idempotent seeds, health failures, consistent error responses, audit encryption and rollback, rejection of audit UPDATE/DELETE/TRUNCATE, and RLS on every application table.

## Foundation design

- `config/permissions.php` maps Administrator, Director, and System Administrator capabilities. Laravel gates enforce these capabilities; no System Administrator financial bypass exists.
- `App\Support\Money` accepts decimal **strings**, supports exact addition/subtraction, and rejects floats, excess precision, and NUMERIC(18,2) overflow. It does not silently round. Payroll rounding remains a Phase 5 decision.
- `App\Services\AuditLogger` requires the caller's database transaction. Before/after payloads and reasons are encrypted. Domain code must supply allowlisted fields, never raw request bodies or credentials.
- PostgreSQL rejects audit updates, deletes, and truncation. Database owners can alter database protections; this is application integrity enforcement, not protection against a database owner.
- All application tables, including infrastructure tables, have RLS enabled with no policies; `anon` and `authenticated` table access is revoked when these Supabase roles exist. Every later migration must protect its new tables too.
- Laravel owns authentication and application data. Supabase Auth, Storage, and the Data API are not used by the application.
- Operational exception logs retain exception type only. Financial audit payloads have no API exposure in this phase; future technical log views must use an explicit safe projection.
- Timestamps are stored in UTC. Business dates and reporting boundaries will use Africa/Kampala after the shift-date rules are settled.

## Repository hygiene

`.gitignore` excludes secrets, dependencies, logs, private exports, real spreadsheets, database backups, Supabase local state, and real Postman environments. `.env.example` and the Postman example contain placeholders or synthetic local-test values only.

Before committing:

```powershell
git status --short
git check-ignore .env sample.xlsx sample.csv backup.sql postman/environments/private.postman_environment.json
git diff --check
```

Never commit real PMC data or credentials. If a secret is committed, rotate it; adding an ignore rule does not remove Git history. No GitHub remote or repository publication is configured in Phase 0.

## Phase boundary and pending decisions

Phases 0 through 6 are complete. Phase 7 code is implemented, with live backup verification deferred by the user until hosting is configured. Phase 7 adds technical monitoring, masked log/PDF access, security incidents, configured email alerts, encrypted local backups and isolated recovery verification. Phase 8 (React frontend) remains next. See the Phase 7 section below for operating commands and production prerequisites.

Phase 3 decisions resolve night-shift dates (starting date), pharmacy linkage (all daily sales in Day), cash counting (before banking), and opening balances (Administrator submission, Director confirmation). The workbook decision includes all active categories while holding zero prices and placeholder names; fractional quantities use channel-level rounding. Phase 5 resolves payroll/payment linkage and director-loan openings. Phase 7 uses the approved local-backup, email-alert and 90-day operational-retention policies. Phase 2 decisions defer salaries, preserve immediate price history, and block department deactivation while active records remain. Phase 1 resolves OTP/password policy, email-change approval, and the password-reset conflict between diagrams 14 and 20 (OTP first for resets).

The Supabase project is named **FPMS** as requested, under the existing organization in `eu-west-1` (Ireland). The application name remains **PFMS**. No organization plan upgrade was requested or performed.

## Phase 7 - System operations and hardening

Approved policy: encrypted daily backups in private local storage, 30-day backup retention, isolated restore verification, in-app incidents plus configured email, manual IP/account intervention, and 90-day operational log retention. Off-site copies must be configured before production.

The System Administrator has technical monitoring access only. The Administrator and Director cannot use these endpoints. Every endpoint below is under `/api/v1/operations`:

| Method | Path | Purpose |
| --- | --- | --- |
| GET | health | Latest health sample, worker/scheduler heartbeats, open incident count and configuration findings |
| POST | diagnostics | Collect a health sample and audit the diagnostic action |
| GET | logs | Masked security, error, activity or user-access metadata |
| GET | logs/pdf | Download technical or vulnerability logs as PDF |
| GET | incidents | Paginated incident history; optional open/closed status |
| POST | incidents/{id}/close | Resolve with current version, resolution_code and encrypted audit reason |
| GET / POST | ip-blocks | List masked addresses / manually block an address for 1-168 hours |
| POST | ip-blocks/{id}/revoke | Revoke a block with an audited reason |
| GET | scans | Dependency advisories, available direct-package updates and configuration findings |
| GET | backups | Backup completion, size and isolated verification status; no files, keys or financial data |
| POST | client-events | Authenticated frontend error codes only; any active role, 5 requests/minute |

Technical endpoints are limited to 30 requests/minute. Log queries require `type`, `from` and `to` (Kampala dates within the last 90 days); lists accept `page` and `per_page` up to 100. PDF exports allow at most 1,000 records: narrow the dates when exceeded. PDFs use an Arial font stack with the installed Liberation Sans fallback. The Postman Phase 7 folder contains 16 requests. Set `operations_from`, `operations_to`, `incident_id`, `incident_version`, `block_id`, `block_ip` and `operations_reason` in a private environment when needed.

### Monitoring and incident handling

Health samples contain database connectivity/latency, host uptime/load, PHP memory, free disk, worker heartbeat, queued/failed job counts and backup timestamps. The scheduler probes every minute. Request logs store route names, method, status, duration, pseudonymous account references and masked IP addresses. They never store request bodies, query values, tokens, names, salaries, sales totals or financial audit payloads. User-access views select only an explicit allowlist of audit action metadata without decrypting audit payloads.

Repeated authentication failures, rate limits, denied access, server/client errors, slow responses, worker failures, overdue backups and scan problems open or update incidents. A small query-pattern detector raises suspicious-request incidents; it is not a general web application firewall. Incident email is deduplicated for 15 minutes and sent to active System Administrators with verified email addresses. IP blocks and account suspension remain manual. Existing user-management endpoints provide suspension and password regeneration. Current-address blocking is rejected to reduce accidental lockout.

Ordinary alerts use the encrypted mail queue. Database-outage alerts can send directly through configured mail using an encrypted recipient cache refreshed by healthy probes and valid for one hour. This allows alerts during a database outage without retaining a stale recipient list indefinitely. SMTP failure is logged generically; an outage is recorded as an incident once connectivity returns. No active verified technical recipient means no email can be sent. Mailpit remains a development inbox, not external email delivery.

Daily security scans run Composer advisory and direct-package version checks, plus configuration checks. Network failure is recorded as incomplete, never as a clean scan. Findings do not automatically install packages, restart services or block users. Application/API responses include no-store, nosniff, frame restrictions and referrer restrictions; HTTPS requests also receive HSTS. Private disks cannot be served through Laravel storage URLs. Financial access permissions and immutable audit protection remain in force.

### Backups and recovery verification

The backup bundle contains a consistent PostgreSQL public-schema snapshot, encrypted invoice/report artifacts, integrity metadata and the application encryption key needed to recover encrypted records. The entire bundle is encrypted using authenticated, streamed XChaCha20-Poly1305 with a separate backup key. Database passwords are passed to PostgreSQL tools through the process environment, not command arguments. Temporary plaintext bundles are kept in a private work directory and removed on completion/failure. The host administrator must protect the filesystem and operating-system account.

Private backup files live in `storage/app/private/backups`. The separate key defaults to `.runtime/backup.key`; initialization creates it once and never prints it. Keep an independently secured recovery copy of this key and the matching application source/Composer lock. Losing the backup key makes the backups unreadable. A database-only copy is insufficient to recover private invoice/report attachments.

```powershell
docker compose --profile recovery up -d --wait restore-db
docker compose exec app php artisan pfms:backup --initialize-key --no-interaction
docker compose exec app php artisan pfms:backup-verify --latest --no-interaction
docker compose exec app php artisan pfms:security-scan --no-interaction
docker compose exec app php artisan pfms:monitor --no-interaction
docker compose up -d scheduler
docker compose exec app php artisan schedule:list --no-interaction
```

`pfms:backup-verify <UUID>` verifies an older retained backup. Verification accepts only the dedicated `restore-db/pfms_restore` target (or `restore-test-db` during tests), resets that isolated public schema, restores the archive and compares every table's row count/content digest. It also checks RLS, the immutable audit trigger, an encrypted audit sample and recovery of all bundled private files. It does not change the source database. The recovery service has no published port, uses temporary database storage and has no application worker attached.

This is a restore rehearsal, not an automatic production failover. Production recovery requires a controlled maintenance window, a verified selected backup, the matching application key/code, restored private files and a separately reviewed connection switch. The API intentionally offers no financial backup download or production-restore action. Backups cannot recover events written after their snapshot.

Scheduled times are Africa/Kampala: dependency scan 01:00 daily; backup 02:00 daily; isolated verification Sunday 03:00; retention cleanup 04:00 daily; failed-job pruning 04:30 daily. Backup creation, verification and pruning share a recovery lock. Backups older than 30 days are removed except the newest successful copy, which is retained as a safety fallback. Encrypted financial audit history is never pruned. Closed incidents and masked operational records are retained for 90 days; open incidents remain until resolved. Framework logs rotate daily with a 90-file limit; pre-existing single-file logs require a separate retention review.

The scheduler, worker and recovery database must be running, and this computer must be awake. A stopped host cannot send its own outage alerts; production also needs external availability monitoring. Local-only backups do not protect against loss of this computer. Before production, configure and verify off-site encrypted copies, secure key escrow, real SMTP, verified technical recipients, HTTPS and debug-disabled deployment.

### Phase 7 validation

Tests use only `test-db/pfms_test` and `restore-test-db/pfms_restore`, with forced synthetic credentials. Start both test services before running the full suite:

```powershell
docker compose --profile test up -d --wait test-db restore-test-db
docker compose exec app php artisan test --compact
```

Coverage includes role separation, safe log projections/PDFs, incident deduplication and version conflicts, manual block expiry/revocation, security headers, database-outage email without a queue, retention without financial audit deletion, frontend field rejection, authenticated backup encryption, corrupt/truncated/wrong-key rejection, unsafe recovery-target rejection, artifact recovery and a real isolated PostgreSQL restore.

Full regression validation: 180 tests passed with 1,413 assertions. The dependency advisory audit found no known vulnerability advisories; the configuration scan identified local-only backup storage, Mailpit and available updates for Laravel, Boost and PHPUnit. No package upgrades were applied.

### Current installation status

Phase 7 migration is applied to FPMS. The application health endpoint responds successfully; worker and scheduler services are running. Live checks confirm RLS on every public application table, no public-schema policies, and the immutable financial audit trigger enabled.

**Live backup/recovery verification is deferred until hosting is configured, as approved by the user on 3 December 2026.** Repeated pg_dump attempts through the session pooler failed with an SSL unexpected-EOF error while reading schema dependencies. The direct database endpoint is unreachable from this computer/network. No successful live encrypted backup has been created, and no live-data restore is claimed. Failed attempts are recorded as incidents; temporary work files were cleaned up.

The isolated test database backup and restore passed, including encrypted report-file recovery and corruption rejection. This proves the implementation under the tested local conditions; it does not replace the pending live recovery drill. Daily backup and weekly verification schedules are configured, but successful live runs still require a working backup connection. Do not treat this installation as production-ready until the live drill, off-site storage and mail/hosting prerequisites are completed.

At hosting setup, configure a supported direct/session PostgreSQL connection reachable from the host, retain the existing independent backup key, then run `pfms:backup` and `pfms:backup-verify --latest`. Confirm the completed/passed statuses before relying on the schedule. Backups use a read-only repeatable-read snapshot and do not take the hospital-wide financial write lock. Committed invoice/report files are immutable and are copied from the snapshot's references.
