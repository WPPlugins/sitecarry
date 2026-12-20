=== Sitecarry Backup & Migration – Restore, Clone & Cloud Backups ===
Contributors: dotance
Tags: backup, database backup, restore, cloud backup, site migration
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.42.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Back up, restore and migrate your site — files and database in one package — and prove each backup restores before you need it.

== Description ==

Sitecarry builds a single package containing your site's files and a full database
export, then lets you download it from the WordPress admin.

Watch the four-minute tutorial: back up, send to Google Drive, prove the backup restores, restore and move a site.

https://www.youtube.com/watch?v=kjVjTHJSFR8

The build runs in short, resumable slices, so it works on shared hosting where a
single PHP request is capped at 30 seconds. If a request times out, the next one
picks up exactly where the last one stopped.

Each package comes with a standalone installer that restores it onto any server —
the same file works for moving a site to new hosting, cloning live to staging, or
rolling a site back.

**What it does**

* Full site package: files plus a complete SQL export
* Your `wp-config.php` is never archived, so the database password and the login
  keys and salts stay on the server; the restore writes that file itself
* Scheduled backups — hourly, twice daily, daily or weekly, with retention
* Optional incremental file backups, with automatic full backups in between
* Upload to Amazon S3, any S3-compatible storage, FTP or Google Drive — Drive
  connects in one click, or with a Google app of your own if you would rather keep
  the plugin's author out of it entirely
* Restore straight from storage when the archives are no longer on the server
* Email or Slack/Discord notification when a backup fails. The email names every
  detail of your newest backups — where they are, their checksum and, if you allow
  it, the restore passphrase — so you have them even if the site will not open
* Verify that a package is intact, from the admin or WP-CLI
* **Rehearse a backup**, by hand or every week — import it into scratch tables, check
  the row count, prove the result would work as a site, and
  confirm serialized data survives a domain change. Then throw the tables away.
  Nothing on the site is touched
* WP-CLI commands for backing up, listing, verifying and checking status
* Backups run in the background — start one and close the tab
* Resumable build and resumable restore — both survive short PHP execution limits
* Live progress throughout
* **Restore this site with one button** — the package's database is rebuilt in
  tables of its own, swapped in atomically, and the files put back afterwards
* Restores from a package that is **only in storage**: Sitecarry downloads it back
  from Google Drive, S3 or FTP first, resuming if the request runs out of time
* **Migration links** — move a site to another server without downloading and
  uploading a gigabyte by hand: create a link on the old site, paste it into the
  installer on the new one, and the package travels straight between the two servers
* Standalone `installer.php` for moving a site to a different server, where there is
  no WordPress to press a button in
* Serialization-safe URL rewriting, so page builder content survives the move
* Skips caches, `node_modules`, `.git`, and other backup plugins' folders, which is
  usually the difference between a 400MB package and a 40GB one
* Records a manifest describing the origin site (URLs, table prefix, versions)

**Why URL rewriting is the hard part**

WordPress stores a lot of settings as PHP serialized data, where every string
carries its own byte length. Replacing an old domain with a longer one using a
plain search and replace breaks those lengths, and WordPress can then no longer
read the value — which is how a migration quietly wipes widget settings and page
builder layouts. Sitecarry rewrites the serialized form directly and repairs the
lengths, and it also handles the JSON-escaped form (`https:\/\/`) that page
builders such as Elementor store their content in.

**Security**

Packages contain a complete copy of your database. Sitecarry stores them in a
protected folder with an unguessable filename, blocks direct web access via
`.htaccess` and `web.config`, and serves downloads only through an authenticated
admin request — never a public URL.

Every package has its own restore passphrase, shown in the admin and kept out of
the archive. The installer refuses to do anything without it, so an installer
left behind on a server cannot be used by anyone else to overwrite the site. It
also deletes itself and the archive when the restore finishes.

== Bundled fonts ==

The admin screens use Manrope and JetBrains Mono, both under the SIL Open Font
License 1.1. They are shipped inside the plugin, in `assets/fonts`, and nothing is
loaded from Google or any other host to draw them.

== External services ==

Out of the box Sitecarry talks to nothing but your own server. It contacts an
outside service only when you switch one on, and only with what that service needs
to do its job. It never sends usage data, analytics or licence checks anywhere.

**Amazon S3, or any S3-compatible storage** — used only when you set Storage to S3.
Sitecarry sends your backup archives, and the requests needed to list and delete
them, to the endpoint you enter (by default `https://s3.<region>.amazonaws.com`, or
your own for Backblaze B2, Wasabi, DigitalOcean Spaces, MinIO and so on). What is
sent: the archive itself — which contains your site's files and a full database
export — plus the access key you configured, used to sign each request. Nothing is
sent until you save S3 credentials and run a backup.
For any other S3-compatible provider, the terms are that provider's own.

* Service: Amazon S3, provided by Amazon Web Services (`amazonaws.com`)
* Terms of service: [https://aws.amazon.com/service-terms/](https://aws.amazon.com/service-terms/)
* Privacy policy: [https://aws.amazon.com/privacy/](https://aws.amazon.com/privacy/)

**FTP / FTPS server** — used only when you set Storage to FTP. Sitecarry connects to
the host, port and path you enter and uploads the same archives, authenticating with
the username and password you configured. The server is one you choose, so its terms
are your host's. Plain FTP sends that password and the whole archive unencrypted;
the settings screen recommends FTP over TLS for this reason.

**Google Drive** — used only when you set Storage to Google Drive and complete the
connection. Sitecarry sends you to `https://accounts.google.com` to authorise,
exchanges the code at `https://oauth2.googleapis.com/token`, and uploads, lists and
deletes archives through `https://www.googleapis.com/drive/v3` and
`https://www.googleapis.com/upload/drive/v3`. What is sent: the archives, and an
OAuth token belonging to the Google account you authorise. The connection uses an
OAuth client you create yourself, so the traffic is between your site and Google —
it is not routed through us. Only the `drive.file` scope is requested, which limits
Sitecarry to files it created itself.

* Service: Google Drive API, provided by Google (`googleapis.com`, `accounts.google.com`)
* Terms of service: [https://policies.google.com/terms](https://policies.google.com/terms) and [https://developers.google.com/terms](https://developers.google.com/terms)
* Privacy policy: [https://policies.google.com/privacy](https://policies.google.com/privacy)

**dotance.com — only if you choose "Connect with Google"** — Google Drive needs an
OAuth app, and this is the one Sitecarry lends you so connecting takes a click
instead of ten minutes in the Google console. When you press that button your
browser goes to `https://dotance.com/wp-json/dotance/v1/google/start`, on to
Google's own consent screen, and back; your site then collects the resulting
permission from `.../google/claim`, and asks `.../google/token` for a fresh
access token about once an hour while a backup runs. What is sent: your site's
address, and the permission Google issued for the Drive you approved. What is
never sent: your backups — they upload from your server straight to Google — and
no credentials of any other kind. Choose "Use my own Google app" instead and
nothing touches dotance.com at all.

* Service: Dotance (`dotance.com`), the plugin's author
* Terms of service: [https://dotance.com/terms/](https://dotance.com/terms/)
* Privacy policy: [https://dotance.com/privacy-policy/](https://dotance.com/privacy-policy/)

**Slack, Discord, or any incoming webhook** — used only when you enter a webhook URL
on the Notifications screen. Sitecarry posts a short message to that URL when a
backup finishes or fails: the site name, the outcome, the step it stopped on and the
error text. No archive and no credentials are sent. The destination is the URL you
supply, commonly `https://hooks.slack.com/...`.

* Service: Slack incoming webhooks (`hooks.slack.com`)
* Terms of service: [https://slack.com/terms-of-service](https://slack.com/terms-of-service)
* Privacy policy: [https://slack.com/trust/privacy/privacy-policy](https://slack.com/trust/privacy/privacy-policy)
* Service: Discord webhooks (`discord.com`)
* Terms of service: [https://discord.com/terms](https://discord.com/terms)
* Privacy policy: [https://discord.com/privacy](https://discord.com/privacy)

**Another site, by migration link** — used only when you open Restore, choose
Migration link, and paste a link and key that someone gave you (or that you made on
your other site). Sitecarry then sends HTTP requests to the address in that link,
which is a site you name, normally another site running Sitecarry: one request for the
description of the package, then requests for the archive in pieces. What is sent: the
link's token, which is already part of the address, and a signature made with the
package's restore passphrase. The passphrase itself is never sent. What comes back is
the package, which holds that site's files and a full database export, and is saved in
`wp-content/uploads/sitecarry/`. Requests go through WordPress's safe HTTP function, so
addresses on a private network are refused. Nothing is sent until you press **Check
link**. The downloadable installer does the same when you paste a link into it. The
terms are those of the site you name. On the site that made the link, Sitecarry only
answers requests that carry both the token and a valid signature, and contacts no one
itself.
**Your own site** — Sitecarry sends an HTTP request to your site's own
`admin-ajax.php` to start and continue a background backup. That is a loopback
request to your server, not a third party.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`.
2. Activate it through the **Plugins** screen.
3. Open **Sitecarry** in the admin menu and click **Create Backup**.

== Frequently Asked Questions ==

= Where are packages stored? =

In `wp-content/uploads/sitecarry/`, protected from direct web access.

= What happens if I delete the plugin? =

Sitecarry removes its settings and its scheduled events from the database, and stops
scheduling anything. Your packages in `wp-content/uploads/sitecarry/` are left
exactly where they are, on purpose — deleting a plugin should never be the thing
that destroys your last copy of the site. Delete that folder yourself once you are
sure you no longer need what is in it.

= It says to keep the tab open. Why? =

Background backups need the site to be able to send an HTTP request to itself. Some
hosts block that. When Sitecarry detects it cannot, it falls back to running the
backup from your browser instead, which works everywhere but needs the tab left
open. Ask your host to allow loopback requests if you want unattended backups.

= How do I roll this site back to a package? =

Press **Restore this site** next to the package and confirm. Sitecarry offers to take
a backup of the site as it is first, then rebuilds the package's database in tables of
its own, swaps them in, and puts the files back. Nothing is uploaded by hand and no
passphrase is needed — you are already signed in as an administrator.

What it does not touch: `wp-config.php`, your stored packages, and Sitecarry itself.
The tables it replaced are kept for two days, so a change of mind is quick.

If the archive is no longer on this server — a host clean-up, a file deleted by hand — the same button still works: the
package is downloaded back from Google Drive, S3 or FTP first, verified, and only
then restored. Nothing on the site is touched until it is here and proven.

Moving a site to a **different server** is the other case, and it still uses the
downloadable installer — there is no WordPress there yet to press a button in.

= A backup seems stuck. What do I do? =

While a backup is running there is a **Stop backup** button under the progress bar,
and it will tell you if that backup has stopped making progress. Stopping clears
away the half-built package. From the command line, `wp sitecarry stop` does the
same — useful if the admin screen is not loading.

Nothing is lost by stopping: a partial package cannot be restored from anyway.

= Can I run backups from the command line? =

Yes. `wp sitecarry backup` builds one and waits for it, with no execution limit and
nothing to keep open. `wp sitecarry verify --all` checks every package and exits
non-zero if any fails, so it works in a monitoring script. `wp sitecarry status`
prints how the site is protected.

= Does verifying prove the backup will restore? =

No, and nothing short of restoring it does. Verifying proves the archive is the one
that was written, still opens, and holds the files a restore starts from. That
catches truncated uploads, disks that filled mid-write and silent corruption. It
cannot tell you the database inside will import cleanly on a different server.

That last gap is exactly what rehearsing closes — see the next two questions.


= What is the difference between verifying and rehearsing? =

Verifying reads the archive: it confirms the file is the one that was written, that
it still opens, and that the two files a restore cannot start without are inside. It
takes seconds and it cannot tell you the database will import.

Rehearsing imports it. The whole database export is run into tables of the plugin's
own, the row count is compared against what was recorded at backup time, and the
tables are then dropped. Nothing on your site is written to at any point.

That is the difference between "this file is intact" and "this backup works".

= Can it rehearse on its own? =

Yes. Turn on **Rehearse weekly** in Settings and Sitecarry proves the newest full
backup once a week, on Sunday, three hours after your backup hour. You hear from it
only when it fails — the same failures-only rule backups use, for the same reason: a
weekly all-clear stops being read within a month and takes the important one with it.

The hour is not a setting on purpose. It follows the backup hour so the two cannot be
pointed at each other, and a rehearsal stands aside if it finds a backup running.

What gets rehearsed is the newest package that stands on its own. With incremental
backups on, the newest package is usually a difference, so it walks back to the most
recent full one rather than skipping that week.

= Is rehearsing safe to run on a live site? =

Yes, and it is built to be. Every table it creates carries a prefix of its own, every
statement is checked to be acting on one of those tables before it runs, and the
tables are dropped whether the rehearsal passes, fails or is interrupted. Anything a
crash leaves behind is swept away within a day.

It does use processor time and, briefly, database space roughly the size of your
database. It will not start while a backup is running.

= What does rehearsing actually check? =

Six things, in order, and it stops at the first that fails:

1. The archive is the one that was written, and still opens.
2. Every file in it decompresses to the size it claims.
3. The whole database export imports, into tables of the plugin's own.
4. The number of rows matches what was recorded when the backup was taken — which
   catches a dump that imported without error and is simply short.
5. Serialized data survives a domain change.
6. What imported is a WordPress that would work: it knows its own address, it has
   roles, and at least one user holds a role that still exists.

The fifth is the one worth explaining. Widget settings, theme options and every
page-builder layout are stored as serialized data, where each string records its own
byte length. Move to a longer address without repairing those lengths and WordPress
can no longer read the value: the site loads, looks right, and the layouts are gone.
So a rehearsal rewrites the imported rows to a deliberately longer address and checks
WordPress can still read every one of them back.

The sixth catches the other silent one. WordPress stores roles in an option named
after the table prefix, and each user's capabilities under a meta key named after it
too. Restore under a different prefix and rename only the tables, and you get a site
that loads perfectly and locks everybody out. A rehearsal moves the prefix in the
data as a real restore would, then checks a user is still left holding a role that
exists.

To be plain about what step six is: it reads what WordPress reads on its way up. It
does not execute WordPress against the scratch tables. Booting a second WordPress
would mean either a second PHP process — `proc_open` and `exec` are disabled on most
shared hosting — or writing a web-reachable bootstrap into your document root on a
schedule, which is a worse thing to own than the gap it closes.

Nothing is written to your site at any point. The rows are tested in memory, and the
scratch tables are dropped when it finishes.

= Does a passing rehearsal guarantee the restore will work? =

It guarantees more than anything else short of doing it, and less than everything.
It proves the package restores **onto this server** — this PHP, this MySQL. The
server you would actually use in a disaster is a different one, and nothing but a
real restore proves that.

What it does catch is the whole class of failures that make a backup useless without
announcing itself: a truncated dump, a corrupt entry in the middle of the archive, a
database export that is short of rows.
That last gap is what **rehearsing** closes — see below.

= The server is gone. How do I restore? =

Upload `installer.php` into the target folder on the new server, open it, and enter
the package passphrase. If it cannot find the archives it will offer to download
them from your storage — enter a read-only key for that bucket when it asks. Keep a
copy of `installer.php` somewhere other than the site it protects; it is small, and
without it you would have only the archives.

= What do I need to restore an incremental backup? =

Every archive from the last full backup up to the one you are restoring. The
Sitecarry screen tells you how many that is, and the installer refuses to start
while any of them is missing rather than restoring half a site. If that sounds
fragile, leave incremental off — every package is then complete on its own.

= How do I move a site to a different server? =

Download both the Archive and the Installer from the Sitecarry screen, upload them
into the target folder on the other server, create an empty database there, then
open `installer.php` in a browser and enter the package's restore passphrase.

= Does it work on SQLite? =

No, and it tells you rather than pretending. The database export is MySQL, and the
restore installer connects through mysqli, so a package taken on SQLite could not be
restored. On such a site — WordPress Playground, or the SQLite database integration
plugin — the Backups screen says so and the button is disabled.

= What happens when I press "Connect with Google"? =

Google asks whether you allow Sitecarry to keep files in your Drive, and the
permission it issues is handed to your site through dotance.com, which is where
the Google app being borrowed lives. After that your backups upload from your
server straight to Google; dotance.com only turns that permission into a fresh
access token roughly once an hour, because only it holds the app's secret.

If you would rather have nobody in the middle, open "Use my own Google app" on
the Storage screen and create an OAuth client of your own — about ten minutes,
once, and then the plugin talks only to Google.

Sitecarry asks for the narrowest Drive scope that exists: it can see the files it
created itself and nothing else in your Drive.

= Is wp-config.php inside the package? =

No, and deliberately. It holds your database password and the eight authentication
keys and salts that sign every login cookie on the site — secrets that should never
leave the server, least of all inside an archive that gets uploaded to cloud storage.

A restore does not need it. Onto an existing WordPress install the installer keeps
that site's own `wp-config.php` and rewrites the database settings in it; into an
empty folder it writes a fresh one from what you type in, with newly generated keys.
On a multisite, add the multisite constants back by hand after restoring into an
empty folder.

= A restore in 1.34.0 locked me out of wp-admin. How do I get back in? =

Update Sitecarry to 1.35.0 or later — through Plugins if you can still reach it,
otherwise by uploading the new version over the old one with FTP or your host's
file manager. The first page load afterwards puts the user roles back by itself;
then log in as usual. Your content was restored correctly and nothing was lost:
only the names of the role entries were wrong.

= Does the notification email include my restore passphrase? =

Yes by default, and you can turn it off under Sitecarry, Notifications. The passphrase
lives only on your server and is not inside the archive, so a server that is lost takes
it along; the email is the one copy that is not on it. It is never sent to Slack or
Discord. The installer itself is never attached: it is made on the Backups screen and
is never written to disk.

= Can I restore a package I was given without the installer? =

Yes, if the new site already has WordPress and Sitecarry. Open **Sitecarry, Restore** and choose
how the package reaches the site: upload the zip, paste a migration link and its key, or pick a
package already in `wp-content/uploads/sitecarry/`. Enter the key, check what the screen says
about the package and this site, and press **Restore this site**.

A package made on another address has its addresses changed to this site's. Because its users
come with it, you are signed out when the database is swapped in; log in again with the old
site's administrator. The installer is only needed when there is no WordPress to run Sitecarry on.

= How does a migration link work, and is it safe? =

On the old site, open the More menu of a full backup and choose **Create migration link**. You
get a link and a key (the package's restore passphrase). On the new server, upload only
`installer.php`, open it, enter the key, and paste the link where it says the archive is
missing. The installer downloads the package from the old site itself, a piece at a time, and
then restores it. Nothing goes through your own computer.

The link names one package, works for one download and stops after the time you chose (an
hour, a day or a week). You can revoke it at any time. It is not enough on its own: every
request must carry a signature made with the key, and the key itself is never sent anywhere.
Send the link and the key by different routes. A package holds your whole database.

= Can I restore while the site is live? =

Yes, and visitors see a short "being restored" page while it runs — no file is
written into your site root to do that, and scheduled tasks are held back so nothing
writes into tables that are about to be replaced. Keep the tab open; if it closes,
reopening the Backups screen picks the restore up where it stopped.

If a restore stops halfway through putting files back, the database is already the
package's and the files are part old, part new. The screen says so and offers both
ways out: carry on, or restore the safety backup it took at the start.

= Why does moving to another server not run inside WordPress? =

Because it replaces the very files WordPress is running from. Anything doing that
from inside WordPress would be pulling the floor out from under itself partway
through. The installer is a standalone program that never loads WordPress.

= Can it restore into a database that already has a WordPress install? =

Only if it uses the same table prefix, and it will replace those tables. Changing
the table prefix during a restore is not supported yet — use an empty database.

= How large a site can it handle? =

Comfortably into the tens of gigabytes. Sitecarry writes its own archive format
rather than using PHP's zip extension, appending each file to the end and never
rewriting what is already there — so the work grows with the size of the site
instead of with the square of it. ZIP64 is used automatically, so neither the
archive nor any file in it is capped at 4GB.

You still need free disk space for the package, and enough for the database export
while it is being written.

= Can I make backups faster? =

Three things matter, in order.

Compression is the big one, and Sitecarry already avoids most of the cost: images,
video, audio, fonts and archives are stored as they are, whatever level you pick,
because compressing them again is pure waste. If the server is slow and disk is
cheap, set compression to None.

Second, exclude what you do not need. A folder of raw video in uploads will
dominate everything else.

Third, let it run in the background rather than from a browser tab, or use
`wp sitecarry backup`, which has no execution limit at all.

= Where can I see what is inside before installing? =
Screenshots, what is inside, the release history and answers to setup questions are on the [Sitecarry page at dotance.com](https://dotance.com/plugins/sitecarry/).

== Screenshots ==

1. Whether the site is protected right now, in one line, with every package, whether it has been proven to restore, where its copy lives, and what has happened over the past month.
2. When backups run, how many are kept, the weekly rehearsal that proves the newest one still restores, and what goes into a package.
3. Sending finished packages to Google Drive, Amazon S3, anything that speaks the same protocol, or FTP, with the copies already sent away listed beside it.
4. Being told when a backup fails, by email or into Slack or Discord, and a preview of what the email says.
5. Restore this site: what will be replaced, a safety backup of the site as it is now, and the checks made before anything changes.
6. The notification email: your newest backups with where each is stored, its checksum and the restore passphrase, so the details are in your inbox even if the site will not open.
7. Moving a site without downloading anything: a migration link and its key, to send by different routes. The link works once, expires, and can be revoked.
8. The installer on the new server: paste the migration link and the backup comes straight from the old site, with nothing downloaded to your computer first.
9. The Restore tab: bring a package in by uploading the zip, pasting a migration link, or picking one already on the server. No installer needed.
10. The key and what Sitecarry found: where the package came from, its size, whether the key is right, and the checks made against this site before anything changes.
11. The confirmation: a backup of the site first, the old site's address changed to this one's, and the sign-out that follows because the users are the old site's.

== Changelog ==

= 1.42.1 =
* Security: the one-button restore now refuses archive entries whose paths point outside the site (the standalone installer always has), so a crafted package uploaded or pulled from another site cannot write elsewhere on the server.
* Fixed: the installer no longer writes a broken wp-config.php when a database password contains a dollar sign followed by a digit, or ends in a backslash.
* Fixed: with "every table in the database" switched on, a package can now be rehearsed and restored from inside WordPress: tables of other prefixes are left to the standalone installer and the report says so, instead of the import stopping. Sitecarry's own scratch tables are never dumped, and a backup waits while a rehearsal runs.
* Fixed: an increment no longer lists a file as deleted when it was merely unreadable, over the size limit, or newly excluded — restoring a chain could delete files that were still on the site.
* Fixed: resuming a backup mid-table over a BINARY primary key, or mid-folder over file names that are not valid UTF-8, could silently skip or repeat rows and files. The resume positions now survive the state file unchanged.
* Fixed: a crash in the moments around the database swap could leave a restore that failed on every retry with "the imported tables went missing", although the swap had succeeded. The swap is recorded the moment it happens, a re-run recognises it, the restore's progress file is written so a crash cannot truncate it, and a running restore cannot be started a second time from another tab.
* Fixed: two processes could in rare timing both take over the lock of a stalled backup and write the same archive at once.

= 1.42.0 =
* New: after every upload Sitecarry asks the destination what it now holds and compares it with the package: size and checksum on Google Drive and Amazon S3, size on FTP. A copy that does not match is deleted, reported, and not counted as an off-site copy. Packages say "Checked on Google Drive".
* New: Test connection now uploads a 12 MB file in pieces, the way a real backup goes up, reads it back to compare, deletes it, and shows each step. When it fails it says what to do, in plain words (a wrong secret key, the wrong region, a removed Google sign-in, an FTP password).
* New: when storage stops accepting Sitecarry (Google sign-in removed, S3 keys refused, FTP login failing), the Backups and Storage screens say so with a Reconnect button, and one message is sent at once instead of at the next failed backup. Google Drive's "too many requests" answers are waited out and retried.
* New: one message when a scheduled backup is late (daily: no backup for 2 days, weekly: 9 days), then quiet until a backup works again. Both new alerts can be switched off under Notifications.
* New: every package has a "What is inside" report: tables, files, what was left out and why, and its checksum. A package that left a file out says "Done, with 1 warning".
* New: a Space card shows what the packages, the site and the free space on the server come to. Settings can cap the packages at a number of gigabytes, whole sets at a time, never the newest. A backup that would leave less than 1 GB free does not start; on shared hosting, which does not report the space a plan has left, the size limit is checked instead. Files left by a backup that stopped are cleared a day later.
* New: a package from MySQL 8 restores onto MariaDB, and the other way round. Collations the new server does not have (utf8mb4_0900_ai_ci, utf8mb4_uca1400_ai_ci) are changed to the closest one it has, in the Restore tab, the installer and the rehearsal; the Restore tab names them before the import starts.
* Tested with WordPress 7.2.

= 1.41.0 =
* New: with storage set up, Create backup first asks where this backup should go: this server and your storage (the usual, what the Storage settings say), or this server only, with nothing uploaded. Scheduled backups always follow the Storage settings.
* New: a package kept on this server can be sent to your storage later, from its More menu ("Send to Google Drive", or wherever your storage is). The upload carries on where it stopped if the page is closed and opened again.

= 1.40.1 =
* Fixed: on LiteSpeed servers a backup running in the background stopped about a second into each step, moved only while a browser tab was open, and was abandoned after five restarts. LiteSpeed stops PHP when the request that started it lets go, and that is how a background step starts. While a job runs, Sitecarry now adds LiteSpeed's noabort rule to .htaccess inside an IfModule LiteSpeed block, and takes it out again when the job ends. Other servers are not touched. If .htaccess cannot be written, the Backups screen says so.
* Fixed: a step that was killed held the job still for five minutes before the next one could start. A running step now refreshes its lock every few seconds, so a lock that has gone quiet, on a job that has not reported in for two minutes, is taken over after two minutes.

= 1.40.0 =
* Changed: the folders other backup plugins keep their archives in (Duplicator, UpdraftPlus, All-in-One WP Migration, BackWPup and similar) are now listed under Settings → Exclude files, so you can see what is skipped and remove a line to include a folder. Sites that already had a list keep it and gain these lines once. Left in, one multi-gigabyte archive from another plugin could make a backup fail with "Lost contact with the server".
* Changed: a single file larger than a set size (1,024 MB by default, 0 for no limit, in Settings) is left out of the backup instead of stalling it, and the package on the Backups screen says which files were left out. A big file that stops the job twice is left out and reported the same way, and progress is saved before and after each big file, so the files already written are not done again.
* Fixed: the Google Drive folder id. Pasting the folder's address from Drive, or an id with a query on the end such as ?dmr=1, is reduced to the bare id, and something that cannot be an id is refused with a message next to the field. Before, the tail was kept and every upload answered "File not found".

= 1.39.2 =
* Fixed: a restore rehearsal or a restore of a package with a large database never finished. The database export was read back from the zip at the point the last request stopped, and on hosts where a zip stream cannot seek the read quietly began again at the first table on every request, so the work repeated for ever and held the server at its CPU limit. The position is now checked, and where the stream cannot seek the bytes already done are skipped. Small databases, which finish in one request, were never affected.

= 1.39.1 =
* New Sitecarry icon: a shield with a download arrow, in the admin menu and on the plugin page.

= 1.39.0 =
* **Fixed: a % in your content came back as a long code after a restore.** Elementor's encoded settings and some URLs have a % in them. The backup wrote each one as WordPress's internal placeholder, so the restored site could stop with a critical error. New backups are written correctly, and a package made by an older version is put right as it is restored.
* For add-ons: a filter, `sitecarry_addon_screens`, lets an add-on put its own screen in the Sitecarry menu and tab bar, with the same header and status bar. Nothing changes on a site with no add-on.

= 1.38.1 =
* **Resume.** A restore that stopped, for a full disk, a file that could not be written or a
  host that cut a request, is now carried on from where it stopped instead of started
  again. The Restore tab offers it as soon as it opens, and the stopped screen has the
  button too. After an import's swap you sign in with the old site's administrator first,
  as the screen says. Nothing already done is done again, and the swap never is.
* Fixed: an import onto a site that did not have the package's folders failed to write
  files, and the package's plugins and theme were loaded before their files were all there,
  which could stop the import with a fatal error. Folders are made level by level now, and an
  import runs on Sitecarry alone and the theme the site had until its files are in place.

= 1.38.0 =
* **A Restore tab.** If you hold a package (the archive and its key) you no longer need
  the installer, as long as the new site already has WordPress and Sitecarry. Open
  Sitecarry, Restore, and bring the package in by uploading the zip, by pasting a
  migration link, or from the folder on the server. The upload goes up in small pieces and
  carries on if the connection drops, so it works on hosts with a small upload limit.
* A package from another address is restored with every address inside the database
  changed to this site's, serialized data included. You are signed out afterwards, because
  the users are now the old site's: log in as the old site's administrator.
* The key is checked against the package itself before anything is touched, and a wrong
  key is throttled.
* The installer is still there for a server with no WordPress yet.

= 1.37.0 =
* **Migration links.** Create one from a full backup's More menu and paste it into the
  installer on the new server: the package is downloaded straight from the old site,
  piece by piece and resumable, so nothing passes through your computer. A link works
  for one download, lasts an hour, a day or a week, can be revoked, and is useless
  without the key, which is never sent: the installer signs each request with it.
* The installer has the new look, shows its four steps, and says what to do when the
  archive is not beside it.

= 1.36.1 =
* Fixed: a long email address under Alerts on the Backups screen was broken in the
  middle of the address. It is cut with an ellipsis now, and the full address shows
  when you hover over it.

= 1.36.0 =
* **A new look.** Every screen is redesigned. The header says whether the site is
  protected, each package shows its proof and where its copy lives, and Restore
  is a confirmation dialog followed by a screen that follows the six steps.
* **The notification email carries everything** about your newest backups: where
  each is stored, a link, its checksum and size, and the restore passphrase (an
  option, on by default, and never sent to Slack or Discord). If the site will
  not open, the details are already in your inbox.
* A polite, dismissible request for a review appears on the Backups screen after
  a week of use. It asks once, accepts "later" or "I already did", and nothing
  is ever held back.
* Reopening Backups during a restore now carries it on, as the readme said it
  would. The plugin list shows the author as Dotance.

= 1.35.0 =
* **Important fix: restoring in 1.34.0 locked administrators out.** The restore
  renamed the user-role keys to its scratch prefix and then renamed the tables
  back, so afterwards wp-admin said "Sorry, you are not allowed to access this
  page". Your content was restored correctly and nothing was lost. Updating
  repairs the next restore, and every restore now checks that an administrator
  can still manage the site before it reports success. A site that a 1.34.0
  restore already locked out gets its administrators back on the first page load
  after updating.
* Fixed: after a restore finished, a site using a persistent object cache could
  keep showing "being restored" for up to an hour. The lock is now a file beside
  your packages, which the restore never replaces and no cache holds.
* **Restores from storage, not just from the server.** When the local archive is
  gone, Restore downloads the package back from Google Drive, S3 or
  FTP first — in resumable slices, so a big package survives a short request
  limit — verifies it, and only then restores. Nothing on the site is touched
  until the archive is here and proven, and a half-arrived download is never
  mistaken for a package.
* The confirmation says how much will be downloaded and where from, before you
  agree to it, and the progress line counts the bytes as they arrive.
* Google Drive can now be restored from inside WordPress. The standalone
  installer still refuses to carry Google credentials, which is why it asks you
  to download those archives by hand.
* Fixed: a second restore within two days stopped at the swap. The tables the
  first restore kept were still under the names the live tables move to, and MySQL
  will not rename onto a name that exists. They are cleared as the swap starts now,
  so restoring twice in a row works — nothing was ever lost, the swap simply
  refused.
* Fixed: a restore interrupted before the swap no longer holds the front end on the
  "being restored" page for the rest of the hour. Until the swap the site is
  untouched, so the hold now lets go after a few minutes; after the swap it stands,
  because the site really is half one package and half another.
* Fixed: pressing Restore on a second package while one is already running started a
  second restore on top of the first. It is refused now; reopening the screen still
  resumes the one in progress.
* Fixed: tables that reference each other — Bookly and WooCommerce ship foreign keys
  between their own — could survive being dropped, which left scratch tables behind
  and could make a later swap fail. They are dropped as a set now, and a restore
  stops with a plain message rather than renaming onto tables that are still there.
* An abandoned restore no longer leaves its scratch tables on disk: with no restore
  running they can only be leftovers, so the hourly check clears them.
* New filter `sitecarry_storage_client` for anything that needs to stand in front
  of a storage provider.

== Upgrade Notice ==

= 1.38.1 =
A restore that stopped can now be carried on from where it stopped with a Resume button, and importing a package onto a fresh site no longer stops on missing folders.

= 1.38.0 =
Adds a Restore tab: restore a package from inside WordPress by uploading it or pasting a
migration link, with no installer. A package from another address has its addresses
changed for you.

= 1.37.0 =
Adds migration links: move a site to another server without downloading and uploading
the package by hand.

= 1.36.0 =
A redesigned admin, a safer Restore screen, and notification emails that carry the
details of your newest backups. The restore passphrase is included unless you turn it
off under Notifications.

= 1.35.0 =
Fixes a 1.34.0 restore that left administrators unable to open wp-admin. Update
before restoring. Also restores packages that are only in Drive, S3 or FTP.

= 1.34.0 =
Adds one-button restore: put this site back to any package from the Backups screen,
with a safety backup taken first. wp-config.php, your packages and Sitecarry itself
are never touched.

= 1.15.0 =
Housekeeping and a proper uninstall. Deleting the plugin now clears its settings and
schedules; your backup packages are left where they are.

= 1.14.0 =
Fixes ten bugs, most of them cases where an interrupted backup could resume into a
corrupt archive. Worth taking.
