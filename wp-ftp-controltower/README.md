# WP FTP ControlTower

The tool shows every WordPress site in public_html. It resets passwords and adds users.

## Try it on your own computer

The demo needs Docker. It runs the tool next to two new WordPress sites and touches no real site.

1. Run: bash bin/demo.sh start
2. Open the tool address that the command shows, in Chrome or Firefox.
   Enter the setup code and your name, then register a passkey.
3. Run: bash bin/demo.sh stop

## Install

Follow the [installation guide](../docs/install.md).

## Use

1. Choose a site.
2. Reset a password or add a user.
3. The tool shows the new password once. It sends no email.
4. A site that uses a cache may need a short wait.

## Read the logs of a site

1. Choose a site. Open Logs.
2. The tool shows the newest 200 lines of each log file: the WordPress debug log and PHP error_log files. Errors are red and warnings are brown.
3. To find something, enter a word in Search the logs, for example Fatal error or a plugin name. The tool shows the newest 200 lines that contain it and counts all of them. It searches the newest 50 MB of each file.
4. To read a whole log, select Download full log. The change log records who downloaded which file.
5. WordPress writes the debug log only when WP_DEBUG and WP_DEBUG_LOG are on in wp-config.php.

The tool reads only files inside the site folder. It does not change or delete the logs.

## Add an administrator

All administrators have equal rights.

1. Log in. Open Administrators. Enter the name of your colleague.
2. Confirm with your own passkey. The tool shows an invite code once.
3. Give your colleague the code privately. The tool sends no email. The code works once, within 48 hours.
4. Your colleague opens the tool, enters the code on the login page and registers a passkey.

To cancel an open invite, open Administrators and cancel it.

## Remove an administrator

1. Open Administrators and remove the person.
2. The person loses access on their next request.

You cannot remove yourself.

## Change log

The Change log page shows the newest 200 changes: password resets, added users, registrations, invites, cancelled invites, removals and log downloads. It holds no passwords or codes.
The entries stay in data/changelog.php. If the tool cannot write that file, it refuses changes and log downloads.

## If you lose a passkey

1. Ask another administrator to remove you and invite you again.
2. If no administrator can log in, delete data/admins.php and config.php on the server. Delete the folder dist on your computer.
3. Repeat steps 3 to 5 of the [installation guide](../docs/install.md).

## Limits

- The tool needs PHP 8.0 or later.
- WordPress multisite is not supported.
- A site appears with a message when its settings cannot be read.
- A host that separates the site folders from each other prevents the tool from reading them.

## Remove the tool

1. Delete the folder public_html/wp-ftp-controltower.
2. Delete the subdomain.
