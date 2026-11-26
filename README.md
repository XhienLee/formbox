# Formbox

**Contact forms for websites that can't run code. Your visitors fill in a form, you get an email.**

Static websites (on Netlify, GitHub Pages or plain HTML) have no place to send a contact form. Formbox is that place. Paste a short snippet into your page, and every message arrives in your inbox and in a simple dashboard, with spam filtered out.

No accounts for visitors, no tracking, no monthly fee. It is a small PHP program you run on your own hosting.

<p align="center">
  <img src="docs/desktop.png" alt="The Formbox inbox" width="560">
  <img src="docs/phone.png" alt="The Formbox inbox on a phone" width="200">
</p>

> **No ready-made website yet.** This is the code for the tool. To use it, someone runs it on a web host that supports PHP. If you are not technical, ask a friend or your hosting company, or follow "Run it" below.

## What is it good for?

- A contact or quote form on a static site
- Sending the same form to several people
- Keeping a record of every message, with a CSV download for your spreadsheet

## How to use it

1. Your host sets it up once (see "Run it").
2. Open **admin.php**, log in and press **Create form**. Give it a name and the email address(es) that should get the messages.
3. Fill in your website's address under "Only accept messages from these websites". This stops other people's sites from using your form.
4. Copy the code Formbox shows you and paste it into your page.
5. Send yourself a test message. It arrives by email and in the dashboard.

In the dashboard you can read messages, mark one as spam (or "not spam"), delete it, download everything as CSV, and change the settings.

## How does it deal with spam?

- A **hidden field** that people never see but robots fill in. A robot is told "thanks" and nothing is kept.
- Messages with **more than 3 links** go to the Spam tab instead of your inbox, so nothing is lost by mistake.
- **Limits** on how fast one visitor can send, and on message size.
- **Website lock**: only your own website can post to your form.

It will not stop a determined human. Nothing does. If a lot of spam still gets through, add a "Your message must be longer than 20 characters" rule in your form.

## Is it safe? What can it not do?

- **Messages sit in the server's database** and travel by email, which is not end-to-end encrypted. Don't use it for passwords or very sensitive data. For that, see [Dropkey](https://github.com/XhienLee/dropkey).
- Emails come from the server's own mail. If they land in spam, set `FORMBOX_MAIL_FROM` to an address on your domain.
- The "website lock" relies on the browser telling the truth, so it stops other websites but not someone sending requests by hand. The spam checks and limits still apply to them.
- It does not have file uploads.

## Questions

**Does the visitor need to do anything?** No. They fill in the form and press send.
**Can I use it with a page builder?** Yes, anywhere you can set a form's "action" address and method POST.
**Can I send to a "thank you" page?** Yes, set it in the form's settings.

---

## For developers

### How it works

- `submit.php?f=<id>` receives the post. It checks the form exists, the Origin (or Referer) is on the allowed list, the rate limit, then cleans the fields (up to 40 fields, 5,000 characters each, 20,000 total; names starting with `_` are reserved), decides if it is spam and stores it in SQLite. Notification emails go out unless it is spam.
- A field named `email` (if valid) becomes `Reply-To`. Recipients and subjects come only from the admin, never from the post, so headers can't be injected.
- It answers JSON if the caller sends `Accept: application/json` or `X-Requested-With`, so you can use `fetch()`. CORS is allowed only for the allowed origins (or any, if none are set).
- The dashboard has no JavaScript. CSV export neutralises cells starting with `= + - @`.
- `core.php` holds the shared basics: data folder, SQLite, CSRF, admin login (5 wrong tries per 15 minutes), rate limits and the page frame.

### Run it

Needs PHP 8.1+ with `pdo_sqlite`. On your own computer:

```bash
export FORMBOX_DATA_DIR=/tmp/formbox-data
export FORMBOX_MAIL_LOG=/tmp/formbox-mail.log   # optional: write emails to a file instead of sending
php admin-password.php
php -S 127.0.0.1:8800
```

Open <http://127.0.0.1:8800/admin.php>. For real hosting use Apache or nginx with PHP-FPM and **HTTPS**, and keep `FORMBOX_DATA_DIR` **outside the web root** (the app refuses to run otherwise).

| Setting (environment variable) | Default | Meaning |
|---|---|---|
| `FORMBOX_DATA_DIR` | `formbox_data` next to the repo folder | Database, secret and admin password hash |
| `FORMBOX_MAIL_FROM` | server default | From address for notifications |
| `FORMBOX_MAIL_LOG` | off | File to write emails to instead of sending (for testing) |
| `FORMBOX_PER_IP_10MIN` | 5 | Messages one visitor can send to one form per 10 minutes |

### Tests

```bash
php tests/run.php
```

39 checks: field cleaning, spam rules, Origin and Referer rules, CORS and preflight, JSON and redirect answers, email contents and header-injection attempts, limits, the inbox (escaping, spam, delete), CSV export and the admin (login, CSRF, validation).

## Need help setting it up?

Made by Ninth Life Labs. Need a custom website, a web app, or a basic security check of your site? Get in touch:

[![Facebook](https://img.shields.io/badge/Facebook-Ninth%20Life%20Labs-1877F2?style=for-the-badge&logo=facebook&logoColor=white)](https://www.facebook.com/profile.php?id=61596408329725)
[![Email](https://img.shields.io/badge/Email-team.ninthlifelabs%40gmail.com-EA4335?style=for-the-badge&logo=gmail&logoColor=white)](mailto:team.ninthlifelabs@gmail.com)

## More tools

**Everyday tools from Ninth Life Labs** (small PHP programs you run on your own hosting)

| Tool | What it does |
|---|---|
| [Sitecheck](https://github.com/XhienLee/sitecheck) | Check a website's security and get a plain-English report |
| [Upcheck](https://github.com/XhienLee/upcheck) | Uptime monitor with a public status page and email alerts |
| [Formbox](https://github.com/XhienLee/formbox) | Contact forms for static websites, with spam filtering |
| [Clientbox](https://github.com/XhienLee/clientbox) | A private place to swap files with each client |

**The key family** (private tools with one key each, no accounts)

| Tool | What it does | Needs a server? |
|---|---|---|
| [Sealkey](https://github.com/XhienLee/sealkey) | Lock a file with a few words, open it later | No |
| [Stowkey](https://github.com/XhienLee/stowkey) | Private online file storage, one key | Yes (PHP) |
| [Sendkey](https://github.com/XhienLee/sendkey) | Send a file through a link that works once | Yes (PHP + SQLite) |
| [Dropkey](https://github.com/XhienLee/dropkey) | A link anyone can use to send *you* a file privately | Yes (PHP + SQLite) |
| [Stashkey](https://github.com/XhienLee/stashkey) | Private notes you open with 6 words | Yes (PHP + SQLite) |
| [Stampkey](https://github.com/XhienLee/stampkey) | Prove a file is yours and unchanged | No |

## Credits

Fonts: Bricolage Grotesque, DM Sans and DM Mono (SIL Open Font License 1.1, in `fonts/`). MIT licensed, free to use and change.
