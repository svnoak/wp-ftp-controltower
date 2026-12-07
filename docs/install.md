# Install WP FTP ControlTower

This guide takes about 15 minutes. You use your hosting panel, an FTP client and a terminal.

## Before you start

You need:

- A hosting account with PHP 8.0 or later, and Apache or a server that reads `.htaccess` files.
- The WordPress sites in the same account. The tool finds sites up to two folders below the folder that holds it.
- FTP access, and a subdomain that you can create.
- PHP or Docker on your own computer, for step 3.
- A device that supports passkeys, for example a phone or a laptop with a fingerprint reader.

In this guide, the sites are in `public_html` and the subdomain is `users.example.org`. Replace both with your own.

## 1. Download the tool

1. Open the [project page](https://github.com/svnoak/wp-ftp-controltower).
2. Choose **Code**, then **Download ZIP**.
3. Unpack the file. The folder `wp-ftp-controltower` holds the tool.

## 2. Create the subdomain

1. In your hosting panel, create the subdomain `users.example.org`.
2. Set its folder (often called the document root) to `public_html/wp-ftp-controltower`.
3. Turn on HTTPS for the subdomain. The tool refuses to open without it.

## 3. Create the upload folder

1. Open a terminal in the folder `wp-ftp-controltower` on your computer.
2. If you have PHP, run:

   ```
   php bin/make-config.php
   ```

   If you have Docker, run:

   ```
   docker run --rm -it -u "$(id -u):$(id -g)" -v "$PWD:/tool" php:8.3-cli php /tool/bin/make-config.php
   ```

3. Enter the subdomain without `https://`, for example `users.example.org`.
4. Enter the IP addresses that may open the tool. To allow every address, leave the line empty.
5. Write down the setup code, for example `Gladly-Copier-5838`. The terminal shows it once.

The command creates the folder `dist/wp-ftp-controltower` with everything that the server needs.

## 4. Upload the folder

1. Copy the folder `wp-ftp-controltower` that was created in the folder `dist`.
2. Add it to `public_html` on your FTP server.
3. Turn on the display of hidden files. Check that the file `.htaccess` is in the folder on the server. It protects the tool.

The server then has the folder `public_html/wp-ftp-controltower`.

## 5. Register your passkey

1. Open `https://users.example.org` in a browser.
2. Enter your name and the setup code.
3. Choose **Register a passkey** and follow your browser.
4. Log in with your passkey. The tool lists your sites.

You are the first administrator. To add a colleague, open **Administrators** and create an invitation.

## 6. Check that the tool is protected

Open each address. It must show an error or an empty page:

- `https://users.example.org/config.php`
- `https://users.example.org/src/WpConfig.php`
- `https://users.example.org/data/admins.php`
- `https://users.example.org/data/changelog.php`

Then open the tool under your main domain, for example `https://example.org/wp-ftp-controltower/`. It must show a refusal.

If an address shows code or data, delete the folder `wp-ftp-controltower` from the server. Then ask your host whether it supports `.htaccess` files.

## Nightly check (optional)

The tool can check all your sites each night. You can skip this section. The tool works without it.

1. In your hosting panel, open the cron jobs.
2. Add a job that runs once a day, with this command:

   ```
   /usr/local/bin/php /home/user/public_html/wp-ftp-controltower/bin/check-all.php >> /home/user/check.log 2>&1
   ```

3. Replace the paths with your own. The PHP path differs per host. Your hosting panel shows it.
4. Set up the job under the hosting account that owns the site files, so the tool can read the results.

The results appear on the **Sites** page.

## Update the tool

1. Download the new version.
2. If the folder `dist` exists on your computer, delete it.
3. Repeat steps 3 and 4 with the same answers, and replace the old files.
4. Keep the folder `data` on the server. It holds your administrators and the change log.

Your passkeys still work, and you do not need the new setup code.

## If something does not work

| What you see | What to do |
|---|---|
| The tool is not set up | Upload the complete folder `dist/wp-ftp-controltower` again. |
| Open this tool over a secure HTTPS connection | Turn on HTTPS for the subdomain, and open the address with `https://`. |
| This address is not allowed to open the tool | Open the exact subdomain from step 3. To change it, delete the folder `dist` on your computer and repeat steps 3 and 4. |
| Your IP address is not allowed | Delete the folder `dist` on your computer. Repeat steps 3 and 4 with your current IP address. |
| The administrator file could not be written | In your hosting panel, allow PHP to write to the folder `wp-ftp-controltower`. |
| A site is missing | Check that the site is at most two folders below `public_html`. Some hosts separate the site folders, and the tool cannot read them there. |
