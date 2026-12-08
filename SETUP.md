# Application portal — setup

## On this computer (Laragon)
Works as is: open `http://localhost/dubai-tech/application.php`.
The database `cbc_admissions` and its tables are created automatically on first use.
Create your admin account once at `http://localhost/dubai-tech/admin/`.

## On the live server
1. Upload the whole `dubai-tech` folder (including `assets/vendor`, `assets/models`, `api`, `lib`, `admin`, `config`, `storage`).
2. Create a MySQL database + user in your hosting panel.
3. Copy `config/env.example.php` to `config/env.php` and fill in:
   - `env` → `production`, `base_url` → your site address
   - `db` → database name, user, password
   - `exotel` → API key/token/SID, **WhatsApp sender number (`from`)** and **approved OTP template name (`template`)**
   - `crm` → `auth_token` (same as now: `applycbc_13-12-2024`)
   - `payment_mode` → `manual` until an online payment gateway is added
4. Make sure `storage/` is writable by the web server.
5. Use **HTTPS** — the CBCAT needs camera/microphone access, which browsers only allow on https.
6. Open `https://your-site/admin/` and create the first admin account.
7. Server limits for video uploads (php.ini or hosting panel): `upload_max_filesize = 120M`, `post_max_size = 120M`.
8. **Interview reminders** — run `cron/reminders.php` every minute. It emails the student and the admissions team on the morning of the interview (08:00) and 15 minutes before it (times in `config/config.php` → `interview`). Each reminder is sent only once.
   - Linux hosting (cPanel → Cron Jobs): `* * * * * php /path/to/dubai-tech/cron/reminders.php`
   - This Windows computer (Laragon), for testing: a Task Scheduler task repeating every 1 minute that runs
     `C:\laragon\bin\php\php-8.3.26-Win32-vs16-x64\php.exe C:\laragon\www\dubai-tech\cron\reminders.php`
   - Admin → **Settings** shows "Reminder schedule: Running" once it works.
9. **Online fee payment (Razorpay)**
   1. Sign up at razorpay.com and complete the business KYC (PAN, bank account, GST if any, website with refund/terms/privacy pages).
   2. Test first: Dashboard in **Test mode** → Account & Settings → API Keys → Generate. Put `key_id` (`rzp_test_…`) and `key_secret` in `config/env.php` → `razorpay`, and set `payment_mode` → `razorpay`.
   3. Dashboard → Settings → **Webhooks** → Add: URL `https://your-site/api/razorpay-webhook.php`, events `payment.captured` and `order.paid`, and a secret of your choice; put the same secret in `razorpay` → `webhook_secret`.
   4. Pay with a Razorpay test card or UPI ID `success@razorpay`; the fee step turns paid and Admin shows the payment id.
   5. Going live: switch the dashboard to **Live mode**, generate live keys (`rzp_live_…`), add the webhook again in live mode, and replace the keys in `config/env.php`.
10. **Online fee payment (NTT Data Payment Services / Atom AIPAY)** — the gateway in use
   1. In `config/env.php` fill the `atom` block from the NTT Data onboarding sheet (merchant ID, transaction password, product ID, AES request/response keys, hash request/response keys) and set `payment_mode` → `atom`.
   2. Ask NTT Data to register the domain **https://careerbuddycollege.com** and the callback / return URL **https://careerbuddycollege.com/api/atom-return.php**, and to confirm AIPAY production is active for the merchant ID.
   3. `base_url` must be `https://careerbuddycollege.com` on the live server — the return URL sent to NTT Data is built from it.
   4. Testing: `'app_fee' => 1` in `config/env.php` charges ₹1. **Remove that line** before real admissions (fee goes back to ₹2500).
   5. **Registration fee** (step 8, only for accepted students) uses the same NTT Data setup. It is ₹50,000; for a ₹1 test add `'reg_fee' => 1` to `config/env.php` and **remove it** before real admissions. Registration payments have transaction ids `CBC<id>R<time>` (application fee: `CBC<id>T<time>`).
   6. If Pay shows "We could not start the payment", look in `storage/logs/app.log` for `Atom AUTH …` — an empty reply means NTT Data rejected the request (password / domain / activation).

## Go-live checklist
1. Upload the folder as it is — **no renaming**. The site picks its settings by itself: this Windows computer uses `config/env.php` (local database, ₹1 test fee), the live server (Linux) uses `config/env.live.php` (Hostinger database `u361610102_cbc_admissions`, `https://careerbuddycollege.com`, real fees ₹2,500 / ₹50,000). Database password changes go in `config/env.live.php`.
2. Do **not** upload `.git/`, or the contents of `storage/videos`, `storage/snaps`, `storage/logs` from this computer (those are test data).
3. Make sure `storage/` (and its sub-folders) is writable, and the site runs on **HTTPS**.
4. Open `https://careerbuddycollege.com/admin/` once (this creates the empty tables) but **do not** fill in the "create admin" form. Instead import `config/admin-account.sql` in phpMyAdmin: it adds the same admin login as on this computer (same username and password) and nothing else, so the live site starts with no test data.
5. Set up the cron job for interview reminders (step 8 above).
6. Make one real ₹2,500 application from your own phone: check the CRM lead (Admin → CRM leads shows "Success"), the payment, and the WhatsApp OTP.
7. CRM course map (ExtraaEdge): College **36** (Career Buddy College); B.Sc Nursing = Level 46 / Program 588, GNM = Level 47 / Program 587, BPT = Level 46 / Program 584. College is in `config/env.php` → `crm.college`; Level/Program per course in `config/config.php` → `programs`.

## Folders
| Folder | What | Web access |
|---|---|---|
| `config/` | settings + secrets (`env.php`) | blocked |
| `lib/` | server code | blocked |
| `cron/` | scheduled jobs (interview reminders), run from the command line | blocked |
| `storage/` | uploaded videos, test snapshots, logs | blocked (served only to logged-in admins) |
| `api/app.php` | what `application.php` talks to | yes |
| `admin/` | admin panel | login required |
| `assets/vendor/mediapipe`, `assets/models` | self-hosted AI for proctoring | yes |

## Where to look when something goes wrong
- `storage/logs/app.log` — server errors, failed WhatsApp OTPs, failed CRM sends
- Admin → **CRM leads** — every lead sent to ExtraaEdge, with a "Retry" button
