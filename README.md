<h1 align="center">🗂️ MicroFinance Archive</h1>

<p align="center">
  <b>Multi-branch digital archiving platform for microfinance institutions</b><br>
  Client records · Scanned documents · Statistics · Role-based access · Automatic backups
</p>

<p align="center">
  <img src="https://img.shields.io/badge/PHP-8.1+-777BB4?style=flat-square&logo=php&logoColor=white" />
  <img src="https://img.shields.io/badge/MySQL-MariaDB-4479A1?style=flat-square&logo=mysql&logoColor=white" />
  <img src="https://img.shields.io/badge/Runs%20on-XAMPP-FB7A24?style=flat-square&logo=xampp&logoColor=white" />
  <img src="https://img.shields.io/badge/Version-2.5.0-1d4ed8?style=flat-square" />
  <img src="https://img.shields.io/badge/UI-French-lightgrey?style=flat-square" />
</p>

<p align="center">
  <img src="screenshots/dashboard.png" alt="Dashboard" width="90%">
</p>

---

## 📌 Overview

**MicroFinance Archive** replaces paper files in microfinance institutions. Each branch registers its clients, scans and files their documents (account opening, loans, other papers), and finds any record in seconds. Head office gets a real-time view of every branch and can compare their output.

The application runs **fully offline** on a local server (XAMPP). It needs no Composer and no internet connection, because all libraries are bundled.

> This repository is a **demo version** with generic branding. It contains no real client data.

---

## ✨ Key Features

### 🏢 Multi-branch
- Branches organised by **region (the 10 regions of Cameroon) and city**
- **Strict data isolation**: each branch sees only its own clients, documents, exports and users, and the server checks this on every page and every file
- Users choose their branch at login, and logging into the wrong branch is refused
- Head office has a **global view** with a branch selector and **branch & region comparison** charts
- Clients can be transferred between branches together with all their archives

### 📁 Document archiving
- **Unlimited documents per client** in 3 categories: *Account opening*, *Loan*, *Other*
- PDF, Word, Excel, PowerPoint, OpenOffice, text and image files, up to 5 MB each
- The **real file type is checked** (not just the extension), and heavy phone photos are compressed automatically
- In-browser preview for PDFs and images; documents can be reclassified or renamed
- A **"Missing documents"** alert appears when no account-opening file is archived

### 👥 Client management
- Validated forms: unique ID card number, phone, email and country list
- **ID card expiry alerts** (expired, or expiring within 60 days)
- **Duplicate detection** on ID card number, plus name + first name + date of birth
- **Full change history** (before/after values, who and when) on every record
- Unique references (`MFA-2026-000042`) and printable client sheets

### 🔐 Roles & security
| Feature | Agent | Branch manager | General admin | Super admin |
|---|:-:|:-:|:-:|:-:|
| Scope | Own branch | Own branch | All branches | All branches |
| Create / view clients, add documents | ✔ | ✔ | ✔ | ✔ |
| Edit / delete / transfer clients | — | — | ✔ | ✔ |
| Import | — | ✔ | ✔ | ✔ |
| Manage users | — | Agents only | All except super admin | All |
| Branches | — | — | ✔ | ✔ |
| Logs & maintenance | — | — | — | ✔ |

- **Temporary edit rights** (1, 3 or 7 days, or unlimited), revocable at any time
- Hashed passwords, CSRF protection, account lockout after failed attempts, session timeout
- A complete **activity log** with filters and CSV export

### 📊 Statistics & exports
- Daily, weekly, monthly and yearly views, broken down by account manager, branch and region
- **Excel / CSV / PDF / image exports**, with one sheet per branch in Excel files
- **Smart import** from Excel, CSV or text PDFs, with automatic column mapping, preview and undo

### 🛠️ Maintenance
- **Full ZIP backup** (database + all scanned files + avatars) and one-click restore
- **Scheduled automatic backups** (daily, weekly, monthly, every X hours or calendar dates) with a copy to an external drive
- A Windows Task Scheduler installer (`.bat`)
- A **system health panel** showing disk space, database size, response time and growth forecast
- Tested with **150,000 clients and 300,000 documents**: the dashboard loads in under 0.1 s thanks to caching

---

## 🖼️ Screenshots

| Login | Client management |
|---|---|
| <img src="screenshots/login.png" width="100%"> | <img src="screenshots/clients.png" width="100%"> |

| Statistics |
|---|
| <img src="screenshots/statistics.png" width="100%"> |

---

## 🚀 Installation (XAMPP – Windows)

1. Clone or download this repository into `C:\xampp\htdocs\`:
   ```bash
   cd C:\xampp\htdocs
   git clone https://github.com/Junior-DJOUAKEP/microfinance-archive.git
   ```
2. Start **Apache** and **MySQL** from the XAMPP control panel.
3. *(Optional)* Copy `includes/config.example.php` to `includes/config.php` and edit your database settings. Without it, the XAMPP defaults (`root`, empty password) are used.
4. Open **http://localhost/microfinance-archive/**. The database is **created automatically** on first launch.
5. Log in with **`super` / `Super123`** and choose the **DIRECTION GÉNÉRALE** branch, then **change this password immediately**.
6. Create your branches (**Agences** menu), then one manager per branch (**Utilisateurs** menu).

### Recommended `php.ini` settings
```ini
upload_max_filesize = 12M
post_max_size = 64M
memory_limit = 256M
extension=gd
extension=zip
extension=intl
extension=fileinfo
```

---

## 🧱 Tech Stack

| Layer | Technology |
|---|---|
| Backend | PHP 8.1+ (procedural, PDO) |
| Database | MySQL / MariaDB (InnoDB, utf8mb4) |
| Frontend | HTML5, CSS3, vanilla JavaScript |
| Charts | Chart.js |
| Exports | SheetJS (xlsx), jsPDF + AutoTable, html2canvas |
| PDF preview | PDF.js |
| Icons | Bootstrap Icons |

```
microfinance-archive/
├── api/            # AJAX endpoints (import, export, search, backups)
├── assets/         # CSS, JS, images, bundled vendor libraries
├── includes/       # Config, DB layer, permissions, business logic
├── storage/        # Documents, avatars, backups (protected, git-ignored)
├── screenshots/
├── database.sql    # Schema (auto-applied on first launch)
└── *.php           # Pages (dashboard, clients, statistics, users...)
```

---

## 🔒 Production Checklist
- Set `APP_DEBUG` to `false` and use a dedicated MySQL user with a strong password
- Enable **HTTPS**
- Move `storage/` outside the web root if possible (otherwise the provided `.htaccess` blocks direct access)
- Schedule regular backups and keep copies off the server

---

## 👨‍💻 Author

**Ing. Junior DJOUAKEP DIEKEP** · Computer Engineer & Web Developer, Douala, Cameroon

[![GitHub](https://img.shields.io/badge/GitHub-Junior--DJOUAKEP-181717?style=flat-square&logo=github)](https://github.com/Junior-DJOUAKEP)
[![LinkedIn](https://img.shields.io/badge/LinkedIn-Junior%20DJOUAKEP-0A66C2?style=flat-square&logo=linkedin)](https://www.linkedin.com/in/junior-djouakep-diekep-6233591b2)

💼 *Need a similar solution for your institution? Get in touch.*

---

© 2026 Junior DJOUAKEP DIEKEP. All rights reserved. This code is published as a portfolio demonstration.
