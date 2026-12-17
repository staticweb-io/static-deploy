=== StaticWeb Deploy ===
Contributors: staticwebio
Tags: performance, s3, security, speed, static site generator
Requires at least: 6.4
Tested up to: 7.2
Stable tag: 9.11.0
Requires PHP: 8.2
License: Unlicense
License URI: https://github.com/staticweb-io/static-deploy/blob/develop/LICENSE

Generate static sites for deployment as files or S3-compatible storage.

== Description ==

Turns your WordPress site into a secure, lightning-fast static website.

= Features =
* Deploy website directly to S3 and CloudFront
* Export website to a directory that can be served by your web server
* Full WP-CLI support

= Speed =

Static websites are many times faster than a normal WordPress server.
A simple S3 + CloudFront setup can easily serve millions of users.
The greatly increased speed generally improves SEO performance.

= Security =

Making the public version of your website a static website allows you to restrict access to your WordPress server.
This dramatically reduces the attack surface of your website and makes expensive WAF services unnecessary.

== Changelog ==

Full changelog available at https://github.com/staticweb-io/static-deploy/blob/develop/CHANGELOG.md

= 9.11.0 =
Add a "Delete Stale Objects" option to the S3 add-on.
Ignore backups, database dumps, logs, and .env files by default in new installs.
Fix paths matching Paths to Ignore still being crawled and deployed if they were detected before the pattern was added.
Fix files that no longer exist or return a 404 not being deleted from the crawled and processed sites.
Fix posts saved outside of wp-admin, such as from the block editor, page builders, or WP-Cron, not queueing jobs.
Fix several issues with processing jobs through WP-Cron.

= 9.10.0 =
Add more columns to the crawled files page.
Show the number of paths crawled so far for running jobs on the jobs page.
Add a "Strip Ports From Rewritten Hosts" option.
Fix S3 deployer concurrency option being ignored.
Fix CloudFront invalidations failing when two deployments finished within the same second.
Fix several cases of jobs failing, blocking other jobs, or waiting too long in the queue.

= 9.9.4 =
Fix crawled redirects getting filenames assigned.

== Upgrade Notice ==

= 9.11.0 =
Existing sites keep their Paths to Ignore. To stop deploying backups, database dumps, logs, and .env files, add the new default patterns listed in the changelog. Also fixes posts saved from the block editor, page builders, or WP-Cron not queueing jobs, and WP-Cron not processing them.

= 9.10.0 =
S3 deploys now respect the concurrency option (default 4 files at once). It was always 1 before, so lower it if your storage provider limits requests. Also fixes jobs getting stuck in the queue and failed CloudFront invalidations.

= 9.9.4 =
Fix crawled redirects getting filenames assigned.
