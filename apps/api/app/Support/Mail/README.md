# Emails

Every email Trik sends is a notification that returns a `TrikMail`: one layout (`resources/views/mail/trik.blade.php`)
drawn from a list of blocks, and a plain-text part made from the same blocks. Drawings: E1 to E16 of the UI refresh.

- **Language:** the person's (`users.locale`), Arabic right to left or English, never both. An address without an account
  gets the workspace's language, its first owner's (`Workspaces\Application\MailRecipients`). `ToPerson::to()` sets the
  name and the language on the notice.
- **Texts** live in each module's `lang/{ar,en}/mail.php`; what all share is in `lang/{ar,en}/mail.php`.
- **Escaping:** the layout escapes everything. Names people type go through `MailText::plain()` (no clickable host), other
  typed text through `MailText::line()`. `**bold**` and `MailText::ltr()` (phones, addresses, codes) are the only marks.
- **Links:** `MailLinks` only: the app (`FRONTEND_URL`), the marketing site (`SITE_URL`) and Trik HQ (`HQ_URL`).
- **Nothing is fetched:** the logo travels inside the email. No tracking pixels, fonts or scripts.
- **New data on a queued notice** is a plain public property with a default, so one queued by the previous release still reads.
- **A new email** is added to `emEmails()` in `tests/Feature/Mail/EmailsTest.php`, which checks all of the above. To look at
  them: `MAIL_PREVIEW_DIR=/some/folder vendor/bin/pest tests/Feature/Mail`, then open the `.html` files.
