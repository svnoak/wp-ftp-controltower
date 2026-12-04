# WP FTP Userdesk

Reset passwords and add users across all your WordPress sites, from one page.

WP FTP Userdesk is for people who keep several WordPress sites on one hosting account. You upload it once by FTP. The sites need no plugin.

## How it works

1. WP FTP Userdesk finds the WordPress sites in your `public_html` folder.
2. You log in with a passkey and choose a site.
3. You reset a password or add a user.
4. WP FTP Userdesk shows the new password once, for example `Gladly-Giddily-Copier-5838`. You pass it on.

You can invite colleagues, and a change log shows who changed what.

## Try it

The demo needs Docker. It runs with two new WordPress sites and touches no real site.

```
bash wp-user-admin/bin/demo.sh start
```

## Install

You need PHP 8.0 or later, a subdomain with HTTPS, and FTP access. Follow the [setup guide](wp-user-admin/README.md#set-up).

WP FTP Userdesk can change the users of every site it finds. Read the [security notes](wp-user-admin/SECURITY.md) before you install it.

## Licence

[MIT](LICENSE). The parts under Credits keep their own licences.

## Credits

- [WebAuthn](https://github.com/lbuchs/WebAuthn) by Lukas Buchs, MIT licence
- [EFF Large Wordlist](https://www.eff.org/dice) by the Electronic Frontier Foundation, CC BY 3.0 US
- [Inter](https://github.com/rsms/inter) by The Inter Project Authors, SIL Open Font License

WP FTP Userdesk is an independent project. The WordPress Foundation does not endorse it.
