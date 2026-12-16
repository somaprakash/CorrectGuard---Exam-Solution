# CorrectGuard---Exam-Solution
# ExamGuard: locked online examination panel

A TCS-iON-style exam site you host yourself.

**Candidates**
- Open a personal link and fill in their details form.
- Read the instructions and click **Start**. The exam goes full screen and the timer starts. It cannot be paused, restarted or undone.
- Answers autosave. The exam submits automatically when time ends.

**Admin**
- Creates exams and questions.
- Sets the opening and closing time.
- Sends each candidate a personal link.
- Watches live, reviews every candidate's answer sheet and evaluates it.

PHP 8.1+ and MySQL/MariaDB (or SQLite for local testing). No Composer, no frameworks, no external CDN.

---

## 1. Deploy on cPanel (recommended)

### A. Create the database
1. cPanel → **MySQL® Databases** → create a database (e.g. `examdb`) and a user with a strong password.
2. **Add the user to the database** with **ALL PRIVILEGES**.
3. Note the full names cPanel shows. They carry your account prefix, e.g. `cpuser_examdb` and `cpuser_examuser`.

### B. Upload the code
1. cPanel → **File Manager**. Upload `ExamGuard.zip` to your home folder (`/home/CPANELUSER/`) and **Extract**. You get `/home/CPANELUSER/examguard/` containing `app/`, `public/`, `bin/` and `data/`.
2. cPanel → **Domains** (or **Subdomains**) → create `exam.yourdomain.com` and set its **Document Root** to `examguard/public`.
   Only `public/` is then reachable from the web. `app/` (which holds your DB password) and `data/` never are.
3. cPanel → **SSL/TLS Status** → run **AutoSSL** so the site works on `https://`.
4. cPanel → **MultiPHP Manager** → set this domain to **PHP 8.1 or newer** (8.3 is fine). Make sure the `pdo_mysql`, `mbstring` and `fileinfo` extensions are on (the defaults).

### C. Configure
In File Manager, copy `examguard/app/config.local.php.sample` to `examguard/app/config.local.php` and edit it:

```php
<?php
return [
    'timezone'  => 'Asia/Kolkata',
    'db' => ['driver' => 'mysql', 'host' => 'localhost',
             'name' => 'cpuser_examdb', 'user' => 'cpuser_examuser', 'pass' => 'YOUR-DB-PASSWORD'],
    'setup_key' => 'any-secret-word',     // needed once, on the first-run admin page
    'enable_check' => true,               // temporary, see next step
];
```

### D. First run
1. Open `https://exam.yourdomain.com/check.php`. Every line should be `[ OK ]`. The tables are created automatically.
   Then set `enable_check` back to `false`.
2. Open `https://exam.yourdomain.com/admin/`. On the first run you create your administrator account (username, password, and the setup key). There is no default password.

### E. The port
There is **no special port**. The link is just `https://exam.yourdomain.com/...` (port 443, which browsers hide).

---

## 2. Run the exam (admin workflow)

1. **Exams → Create exam**
   - Title and instructions.
   - **Duration** (each candidate's own timer, from when they click Start).
   - **Exam opens at / closes at**. Candidates cannot start before or after this window.
   - Tick **Hard stop** so everyone is auto-submitted at the closing time (a late starter gets only the time left).
   - Choose which **candidate details** are required (name, email and mobile are always asked, plus optional fields and your own custom fields).
   - Warnings allowed, shuffle, pass marks, and whether candidates see their score.
   - Tick **Published** when ready.
2. **Questions → Add question**: choose the type.

   | Type | Candidate sees | Marking |
   |---|---|---|
   | Single answer MCQ | radio buttons | automatic |
   | Multiple answer MCQ | tick boxes (all-or-nothing) | automatic |
   | Numerical | number box (optional ± tolerance) | automatic |
   | Short text | one-line box (several accepted answers) | automatic, not case-sensitive |
   | Descriptive | big text area | **you give the marks** |

   Each question has a section (candidates see sections as tabs), marks, negative marks and an optional image. You can add as many options as you want and tick the correct ones.
   You can also import many questions from a CSV (sample: `public/samples/sample_questions.csv`).
3. **Candidates & links**: paste `Name, email` lines. Each candidate gets a **personal link** with **Copy** and **Email** buttons, plus a CSV of all links. They need no password.
   (Candidates with a login ID and password can instead use the common exam link. Create them under **Candidates** in the menu.)
4. **Live monitor**: who is taking the exam, time left, answered count, warnings, and a live feed of events.
5. **Results → Review**: for each candidate you see their typed details, the full violation log and the answer sheet.
   - Override marks per question, add remarks, and mark the evaluation complete (this also releases the score if you enabled "show result").
   - You can also add time, reopen, submit on their behalf, reset warnings, or delete the attempt to allow a retake.
   - **Export CSV** includes all candidate details.

### What the candidate experiences
1. Opens the personal link and fills in the details form.
2. Reads the instructions and ticks "I understand".
3. Clicks **Start exam**. The screen goes full screen and the timer starts on the server.
4. Question palette (answered / not answered / marked / not visited), section tabs, Save & Next, Mark for Review, Clear, Previous / Next, and a summary screen before submitting.
5. Leaving full screen, switching tabs or windows, or refreshing gives a **warning**. The next violation after the allowed number auto-submits. Back, copy/paste, right-click and F5/F12 are blocked and logged.
6. If the tab is closed or the internet drops, the timer keeps running. Opening the link again resumes with all answers.

---

## 3. Honest limits: what a website can and cannot lock

A normal browser page **cannot** physically prevent everything. ExamGuard makes cheating hard and **records** attempts, but:

- It cannot stop Alt+Tab, Ctrl+W/Ctrl+T, a second monitor, a phone camera, remote-desktop tools or a virtual machine. It can only detect most window/tab changes and log them.
- Browsers always let users leave full screen. We detect it instantly, show a blocking warning, count it and auto-submit after the limit.
- A candidate can share their personal link. Logging in again on another device logs the first one out and leaves an entry in the log, but link-sharing cannot be fully prevented without identity checks.

For **high-stakes exams**, add a locked-down client on top of this site:
- Safe Exam Browser (free), or Chrome in kiosk mode on exam PCs.
- A managed ChromeOS kiosk.
- A webcam proctoring service. Webcam snapshots are **not** built into this version.

---

## 4. Local testing (no cPanel)

```bash
php -S 127.0.0.1:8080 -t public        # from this folder
```
Uses SQLite by default (`data/exam.sqlite`). To get a ready-made demo exam plus `admin / admin123`, create `app/config.local.php` containing `<?php return ['seed_demo' => true];` before the first request. Never use `seed_demo` on a live server.
Only `http://localhost` and `https://` allow every browser feature, so use HTTPS for real exams.

## 5. Maintenance

- **Backups:** cPanel → phpMyAdmin → Export your database before each exam day, or use cPanel Backup. If you use SQLite, back up `data/exam.sqlite`.
- **Cron (optional):** `* * * * * /usr/local/bin/php /home/CPANELUSER/examguard/bin/finalize_expired.php` closes and scores timed-out attempts even if nobody is looking.
- **Change admin password:** Admin → Account.
- **Updating:** upload the new files but keep `app/config.local.php`. It is never overwritten.
- **Capacity:** autosave is one tiny request every few seconds per candidate. In my local test 60 simultaneous candidates (about 2,200 requests) ran with zero errors on both SQLite and MariaDB. Shared-hosting limits (PHP workers, CPU quota) decide your real ceiling, so do a trial run with your actual candidate count.

## 6. Folder map

```
app/        PHP code, config (config.local.php = your settings)   <- not web-accessible
bin/        optional cron script                                   <- not web-accessible
data/       SQLite file (only if you use SQLite)                   <- not web-accessible
public/     the website (document root)
  index.php login.php join.php dashboard.php exam.php api.php check.php
  admin/    the admin panel
  assets/   app.css (Arial), exam.js (locked exam screen), admin.js
  uploads/q question images
  samples/  sample CSV
```
