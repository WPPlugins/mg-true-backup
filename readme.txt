=== MG True Backup – Backup, Restore, Migration & Staging ===
Contributors: mahekgiri1920
Tags: backup, restore, migration, staging, cloud backup
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.2
Stable tag: 1.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Back up, restore, migrate and create one-click staging sites. Cloud backups to Google Drive, Dropbox, OneDrive, S3 and FTP.

== Description ==

MG True Backup keeps your WordPress site safe and lets you test changes without risk — all from your dashboard. You never need a hosting control panel, FTP or phpMyAdmin.

= Backup =

* One-click backups of the whole site, or only the parts you choose: database, plugins, themes, media uploads and other files.
* Everything goes into a single `.asb` file you can download, restore or move to another site.
* Works on cheap shared hosting: large sites are processed in small steps, so PHP time limits never stop a backup.
* Optional AES-256 password encryption of the whole backup, including the database.
* Leave out post revisions, spam comments, inactive plugins or themes, chosen database tables, or any folder.
* "Analyze site" shows the size of each part, very large files, the biggest tables and free disk space before you start.

= Automatic backups =

* Schedules every 2, 4, 8 or 12 hours, daily, weekly, every two weeks or monthly — at the time of day you choose.
* Automatic backup before WordPress, plugin and theme updates.
* Email report after each automatic backup, with the log attached.
* Retention rules: keep the newest N backups, delete backups older than X days, or cap the total size. Lock a backup to keep it forever.

= Cloud storage =

Send backups off your server, so you can recover even if the hosting account is lost:

* Google Drive, Dropbox and Microsoft OneDrive — connect your account with one click.
* Amazon S3 and S3-compatible services: Wasabi, Backblaze B2, Cloudflare R2, DigitalOcean Spaces, MinIO and more.
* FTP and FTPS (encrypted FTP).
* Use several destinations at once. Keep a local copy, or store backups only in the cloud.
* Browse cloud backups, download one to the site and restore it — ideal for moving to a new host.

= Restore and migrate =

* Restore with one click — everything, or only the database, plugins, themes, uploads or other files.
* Drag and drop a backup from another site, of any size (uploaded in chunks).
* Site address and server paths are updated automatically everywhere in the database, including serialized data from page builders and widgets.
* The live database is only switched over at the very end, in one step, so the site keeps working during the restore.

= Staging =

* Create a private copy of your site in a sub-folder (for example `yoursite.com/staging`) with one click — in the same database, no hosting access needed.
* Staging sites are hidden from search engines, only visible to logged-in users, never send emails and show a red "STAGING SITE" badge.
* **Push to live**: when you are happy with your changes, copy them to the live site — choose the parts and database tables. The live site is backed up first, so a push can always be undone.

= Tools =

* Database search & replace, safe for serialized data, with a dry run.
* Activity log of the last 50 tasks with full logs.
* Export and import plugin settings.
* WP-CLI commands: `wp asbs backup`, `list`, `restore`, `browse`, `delete`, `upload`, `fetch`, `staging`, `search-replace`, `log`.

== External services ==

This plugin only connects to an external service when **you** set it up on the plugin's Storage tab and switch it on (or click "Test connection", "Connect" or "Browse backups"). Nothing is sent anywhere by default, and the plugin contains no tracking or analytics.

When a destination is used, the plugin sends your backup files (`.asb` archives, which contain your site's files and database — encrypted if you set a password) and the credentials you entered for that service. It also lists, downloads and deletes backup files it previously stored there.

* **Google Drive** (Google LLC) — used to store backups in your Google Drive. Sign-in and API endpoints: accounts.google.com, oauth2.googleapis.com, www.googleapis.com. [Terms of Service](https://policies.google.com/terms), [Privacy Policy](https://policies.google.com/privacy).
* **Dropbox** (Dropbox, Inc.) — used to store backups in your Dropbox. Endpoints: www.dropbox.com, api.dropboxapi.com, content.dropboxapi.com. [Terms of Service](https://www.dropbox.com/terms), [Privacy Policy](https://www.dropbox.com/privacy).
* **Microsoft OneDrive** (Microsoft Corporation) — used to store backups in your OneDrive. Endpoints: login.microsoftonline.com, graph.microsoft.com. [Terms of Use](https://www.microsoft.com/servicesagreement), [Privacy Statement](https://www.microsoft.com/privacy/privacystatement).
* **Amazon S3** (Amazon Web Services, Inc.) — used to store backups in your S3 bucket when you choose the S3 destination and leave "Endpoint" empty. The plugin connects to `s3.<your region>.amazonaws.com` to upload, list, download and delete your backup files, signed with the access key you entered. [AWS Customer Agreement](https://aws.amazon.com/agreement/), [AWS Privacy Notice](https://aws.amazon.com/privacy/).
* **Another S3-compatible provider** — when you enter an "Endpoint" on the S3 destination, the same data is sent to that address instead of Amazon. The plugin has no built-in addresses for these providers; common ones are:
  * Wasabi Technologies: [Terms of Use](https://wasabi.com/legal/terms-of-use), [Privacy Policy](https://wasabi.com/legal/privacy-policy).
  * Backblaze B2: [Terms of Service](https://www.backblaze.com/company/policy/terms-of-service), [Privacy Notice](https://www.backblaze.com/company/policy/privacy).
  * Cloudflare R2: [Terms](https://www.cloudflare.com/terms/), [Privacy Policy](https://www.cloudflare.com/privacypolicy/).
  * DigitalOcean Spaces: [Terms of Service](https://www.digitalocean.com/legal/terms-of-service-agreement), [Privacy Policy](https://www.digitalocean.com/legal/privacy-policy).
  * For any other provider, see the terms and privacy policy of the provider you configure.
* **Your own FTP or FTPS server** — backups are sent to the server address you enter. No third party is involved.

For Google Drive, Dropbox and OneDrive you register your own (free) app with the provider and paste its client ID and secret; the plugin never routes your data through any server operated by the plugin author.

== Installation ==

1. Install the plugin from Plugins → Add New, or upload the zip file.
2. Activate it. A new **MG True Backup** menu appears in your dashboard.
3. Click **Backup now** to make your first backup.
4. Optional: set up a schedule on the **Settings** tab and cloud storage on the **Storage** tab.

== Frequently Asked Questions ==

= Where are backups stored? =

In `wp-content/asb-storage/backups-<random>`. The random part makes the folder impossible to guess, so backups cannot be downloaded by URL even on nginx servers (which ignore `.htaccess`). You can also keep copies — or only copies — in cloud storage.

= Can I move my site to another domain or host? =

Yes. Create a backup on the old site, install the plugin on the new site and upload the backup on the Backups tab (or download it from your cloud storage). Links and paths are updated automatically.

= Does staging need a separate database or hosting access? =

No. The staging copy is created in a sub-folder of your site and uses new tables in the same database.

= My server uses nginx. Do staging sites work? =

Yes. On nginx, staging sites use plain permalinks (?p=123) so that every page loads without extra server configuration.

= I forgot the password of an encrypted backup. =

Encrypted backups cannot be opened without their password — there is no back door. Keep your password somewhere safe.

= What happens when I delete the plugin? =

Settings, schedules, temporary files and logs are removed. Your backup files and staging sites are kept, because they are your data. Delete staging sites on the Staging tab and backups on the Backups tab first if you no longer need them.

= Is multisite supported? =

Not yet. Backups work on single sites; staging is disabled on multisite networks.

== Screenshots ==

1. Dashboard with backup status, quick actions and system health.
2. Create a backup — choose parts, label, encryption and cloud upload.
3. Restore dialog — restore everything or only selected parts.
4. Staging sites with Open, WP Admin and Push to live.
5. Push to live — choose parts and database tables.
6. Storage tab — Google Drive, Dropbox, OneDrive, S3 and FTP.
7. Settings — schedule, retention, notifications and exclusions.

== Changelog ==

= 1.5.0 =
* Fix: large backups (over a few hundred MB) could stop downloading part-way on servers that limit how long a PHP request may run. Downloads now come straight from the web server through a temporary private link (valid 2 hours), and fall back to a resumable download.
* Renamed to MG True Backup – Backup, Restore, Migration & Staging.
* All database queries now use $wpdb with prepared statements. Requires WordPress 6.2 or later.
* The storage folder secret is no longer kept in a PHP file; folders are protected with an empty index.html.
* The menu now sits below the core WordPress menu items.
* SFTP storage removed. Use FTPS, S3-compatible storage or Google Drive, Dropbox or OneDrive instead.
* Staging sites define their own WP_CONTENT_DIR and WP_CONTENT_URL.

= 1.3.1 =
* Prepared for WordPress.org: unique `asbs` prefix for all code, options, actions and hooks (settings from earlier versions are moved automatically), translator comments, uninstall clean-up, WordPress-standard inline styles and robots handling.

= 1.3.0 =
* New: Google Drive, Dropbox, Microsoft OneDrive and SFTP storage.

= 1.2.0 =
* New: Push staging to live, with table selection and an automatic safety backup.

= 1.1.1 =
* Security: storage folders now have unguessable names (protection on nginx servers).
* Fix: backups made inside a staging site now include the database.
* Restores check the database before any file is changed.

= 1.1.0 =
* New: encryption, S3 and FTP storage, partial restore, backup before updates, retention rules, site analysis, search & replace, activity log, settings export/import and WP-CLI.

= 1.0.0 =
* First release: backup, restore, migration and one-click staging.

== Upgrade Notice ==

= 1.5.0 =
New name (MG True Backup) and WordPress 6.2 or later required. Your settings, backups and staging sites are kept.

= 1.3.1 =
Internal names changed for the WordPress.org directory. Your settings, backups and staging sites are carried over automatically.
