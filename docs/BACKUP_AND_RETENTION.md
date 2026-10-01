# Backups and archive retention

Written for: whoever looks after the Documate server (IT staff or the developer on duty).

## What the system does on its own

Archived records — document requests and announcements that were deleted — stay in
the archive so they can be restored. They are kept for **two years counted from the
day they were archived**.

Once a record passes two years it is:

1. written into a backup ZIP together with any file the student attached,
2. the ZIP is closed, opened again and every entry checked against the SHA-256
   checksum stored in its `manifest.json`,
3. and only if every check passes are the records deleted from the database.

If anything fails, nothing is deleted and the run is recorded as failed.

## Where backups are kept

```
Doc1/backups/archive/    archive_YYYYMMDD_HHMMSS.zip    cleanup backups
Doc1/backups/database/   database_YYYYMMDD_HHMMSS.zip   scheduled full database backups
```

Both folders sit behind a `.htaccess` that denies the web server, so a backup can
only be downloaded from the Archive page by a signed-in Registrar or Accountant.

Cleanup and scheduled database backups are **kept on the server**. The Archive
page's manual database backup instead downloads a ZIP to the browser's download
location and removes its temporary server copy after sending it. Copy retained
backups or downloaded files to another drive or trusted cloud storage — a backup
that lives only on the same computer as the database is not a backup.

Each cleanup ZIP contains:

| Entry | What it holds |
|---|---|
| `document_requests.csv` | every removed request, with LRN, document, status and dates |
| `announcements.csv` | every removed announcement |
| `files/…` | the files students attached to those requests |
| `manifest.json` | when, by whom, how many records, and a checksum per entry |

A database ZIP contains one `.sql` file (structure and rows of every table) plus its
own `manifest.json`. Restore it with `mysql -u root documate < documate_….sql`.

## The nightly task (Windows Task Scheduler)

Run the cleanup once a night, when nobody is using the system.

1. Open **Task Scheduler** → **Create Task**.
2. General: name it `Documate nightly cleanup`, choose **Run whether user is logged
   on or not**.
3. Triggers → New: **Daily**, start at **01:30**.
4. Actions → New: **Start a program**
   - Program: `C:\xampp\php\php.exe`
   - Arguments: `C:\xampp\htdocs\Doc1\tools\run_retention.php --database`
   - Start in: `C:\xampp\htdocs\Doc1`
5. Settings: tick **Run task as soon as possible after a scheduled start is missed**
   (the school's computer is not always on at 01:30).

`--database` also takes a full database backup each night. Drop it if you only want
the archive cleanup.

The same command can be run by hand to check it works:

```
C:\xampp\php\php.exe C:\xampp\htdocs\Doc1\tools\run_retention.php --dry-run
```

`--dry-run` lists what would be removed and changes nothing.

## What the Archive page offers

- **Run cleanup now** — the same routine, started by hand.
- **Back up database** — asks for confirmation, then downloads a full database ZIP.
- the list of retained cleanup and scheduled database backups, each downloadable.
- the records that are next to be removed, with the date each was archived.

## The safety net

If the nightly task has not run successfully for more than **seven days** and
something is already past its two years, the cleanup runs by itself the next time
someone opens the Archive page. It uses exactly the same backup-and-check routine,
so it can never delete anything that is not already inside a verified backup.

This is a safety net, not the plan: if it keeps firing, the scheduled task is not
running and should be fixed.

## If something goes wrong

- **"PHP cannot write ZIP files on this server"** — enable `extension=zip` in
  `php.ini` and restart Apache. Until then nothing is deleted.
- **A run is recorded as failed** — the backup was written but could not be read
  back, so the records were left alone. Check free disk space, then run it again.
- **A record was removed too early** — find its ZIP in `backups/archive`, open the
  CSV and re-enter the record, or restore the matching database backup.
