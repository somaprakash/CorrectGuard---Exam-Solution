# CorrectGuard---Exam-Solution
# ExamGuard: locked online examination panel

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
   - **Single open link for everyone** (optional): tick it and copy the link from the exam list. Candidates open it, type their name and details, submit, and the exam instructions open. Nothing else to set up. The same email can register only once per exam; the same email + mobile can come back to resume a running exam.
   - **Browser**: choose "Google Chrome or Microsoft Edge only". Anyone using another browser (or a phone) is told to copy the link into Chrome or Edge.
   - **Lockdown & proctoring**: see section 3.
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
3. **Candidates & links** (skip this if you use the single open link): paste `Name, email` lines. Each candidate gets a **personal link** with **Copy** and **Email** buttons, plus a CSV of all links. They need no password.
   (Candidates with a login ID and password can instead use the common exam link. Create them under **Candidates** in the menu.)
4. **Live monitor**: who is taking the exam, time left, answered count, warnings, and a live feed of events.
5. **Results → Review**: for each candidate you see their typed details, the full violation log and the answer sheet.
   - Override marks per question, add remarks, and mark the evaluation complete (this also releases the score if you enabled "show result").
   - You can also add time, reopen, submit on their behalf, reset warnings, or delete the attempt to allow a retake.
   - **Export CSV** includes all candidate details.

### What the candidate experiences
1. Opens the personal link or the single open link and fills in the details form.
2. If the exam asks for a specific browser, Safe Exam Browser, camera, microphone or screen sharing, a **system check** on the instructions page asks for each of them. Start stays disabled until all pass.
3. Reads the instructions and ticks "I understand". Clicks **Start exam**. The screen goes full screen and the timer starts on the server.
4. Question palette (answered / not answered / marked / not visited), section tabs, Save & Next, Mark for Review, Clear, Previous / Next, and a summary screen before submitting.
5. Leaving full screen, switching tabs or windows, or refreshing gives a **warning**. The next violation after the allowed number auto-submits. Back, copy/paste, right-click and F5/F12 are blocked and logged.
6. If the tab is closed or the internet drops, the timer keeps running. Opening the link again resumes with all answers.

---

## 3. Lockdown & proctoring

Set these per exam under **Exams -> Settings -> Lockdown & proctoring**.

**Safe Exam Browser (SEB) - the real lockdown.** A web page cannot control the computer, so the lock comes from the free Safe Exam Browser app (Windows / macOS). When an exam requires it, the questions load only inside SEB and every other browser is refused by the server.

Setup, once per exam (Exams -> Settings -> **Set up Safe Exam Browser**):
1. **Create exam file.** The admin panel builds the `.seb` file for you: full screen, no Alt+Tab / Ctrl+Esc / Alt+F4 / function keys / right-click / print screen, no virtual machines, no screen sharing, one monitor, no back button. Optional quit password.
2. **Let the server learn it.** Install SEB on your own PC, open the downloaded file, and press *Start waiting* on the setup page (within 15 minutes). SEB walks through three pages by itself and shows "Safe Exam Browser verified". The server remembers what that SEB sends, so you never handle keys. Only a SEB on the same internet address as the admin is accepted while it waits.
3. **Candidates** get a *Download exam file (.seb)* button on the exam page. Exams with the single open link start on the details form; other exams ask for the personal link or code.

If you prefer, expert users can still upload their own file and paste a Config Key / Browser Exam Key under *Advanced* in the exam settings.

First-time check: the exam file and the learning step follow the Safe Exam Browser specification but were tested here with simulated SEB requests, not a real SEB install. Run one test exam with your own SEB before a real exam, and keep "Require Safe Exam Browser" off until it passes. Candidates need a SEB version that sends the request-hash header (Windows 3.x / macOS 3.x).

The server checks the SEB request hash on the exam page and on Start. Inside SEB the full-screen rule is not used because SEB's kiosk mode replaces it.

**Camera, microphone and screen** (tick any of them):
- Candidates must allow the camera / microphone and share their **entire screen** before Start is enabled.
- While the exam runs the browser sends a webcam photo and a screenshot every *interval* seconds (10-120) and records the microphone in 30-second clips. Everything is stored in `data/media/`, outside the website, and shown to admins only.
- Review it on the **Live monitor** (latest webcam and screen picture of everyone taking the exam) and on each candidate's review page (photo grid, screenshot grid, audio players).
- Camera, microphone or screen sharing switched off during the exam shows a blocking warning and counts as a violation until it is switched on again. A very dark camera picture is logged.
- *Only one monitor*: a second monitor is blocked at Start and counts as a warning during the exam (detected by Chrome and Edge).

Notes:
- This is review-based proctoring, not a live video call: a PHP/cPanel host cannot carry real-time video, so the examiner sees pictures every few seconds and plays the audio afterwards.
- SEB normally does not allow browser screen sharing, so for SEB exams use the camera and microphone options and let SEB handle the screen.
- Plan storage: about 20 KB per webcam photo, 60 KB per screenshot, 100-200 KB per audio clip. At a 20 s interval one candidate uses roughly 10-15 MB per hour. Deleting an attempt, an exam or a candidate deletes its recordings.
- Tell candidates beforehand that they are recorded, and keep the recordings only as long as you need them.
- The Chrome/Edge rule is based on the browser's own identification, which a determined person can fake. Use Safe Exam Browser when that matters.

**Other protections that always apply:** full screen with a blocking warning on exit, tab / window switch detection, refresh and back protection, copy / paste / right-click / dev-tools shortcuts blocked and logged, one login per candidate at a time (a new login logs the old one out and leaves a log entry), and a server-side timer that cannot be reset.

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
data/       SQLite file, proctoring media, .seb files              <- not web-accessible
public/     the website (document root)
  index.php login.php join.php open.php dashboard.php exam.php api.php seb.php seb_start.php check.php
  admin/    the admin panel
  assets/   app.css (Arial), exam.js (locked exam screen), admin.js
  uploads/q question images
  samples/  sample CSV
```
