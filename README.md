# WP FTP ControlTower

Reset passwords and add users across all your WordPress sites, from one page.

WP FTP ControlTower is for people who keep several WordPress sites on one hosting account. You upload it once by FTP. The sites need no plugin.

![The users of one site, each with a button to reset the password](docs/users.png)

## How it works

1. WP FTP ControlTower finds the WordPress sites in your `public_html` folder.
2. You log in with a passkey and choose a site.
3. You reset a password or add a user.
4. WP FTP ControlTower shows the new password once, for example `Gladly-Giddily-Copier-5838`. You pass it on.

You can invite colleagues, and a change log shows who changed what.

| Choose a site | Copy the new password |
|---|---|
| ![The list of sites](docs/sites.png) | ![The new password with a button to copy it](docs/password.png) |

## Install

You need PHP 8.0 or later, a subdomain with HTTPS, and FTP access.

1. Create a subdomain that points to the folder `wp-ftp-controltower` next to your sites.
2. Run one command on your computer. It creates the folder to upload.
3. Upload that folder by FTP.
4. Open the subdomain and register your passkey.

The **[installation guide](docs/install.md)** explains each step. It also covers updates and common problems.

WP FTP ControlTower can change the users of every site it finds. Read the [security notes](wp-ftp-controltower/SECURITY.md) before you install it.

## Try it first

The demo runs on your own computer and touches no real site. It needs Docker.

```
bash wp-ftp-controltower/bin/demo.sh start
```

The [user guide](wp-ftp-controltower/README.md) explains the daily use.

## Licence

[MIT](LICENSE). The parts under Credits keep their own licences.

## Credits

- [WebAuthn](https://github.com/lbuchs/WebAuthn) by Lukas Buchs, MIT licence
- [EFF Large Wordlist](https://www.eff.org/dice) by the Electronic Frontier Foundation, CC BY 3.0 US
- [Inter](https://github.com/rsms/inter) by The Inter Project Authors, SIL Open Font License

WP FTP ControlTower is an independent project. The WordPress Foundation does not endorse it.
