# Security

## Data flow

```
administrator's browser
  -> (HTTPS and passkey)
  -> the tool
  -> reads wp-config.php of each site
  -> database of each site
  -> log files inside each site folder (read only)
```

## Threats and defenses

| Who | What they could try | What stops them |
|---|---|---|
| An anonymous visitor | Open the tool and reset passwords or add users | A passkey and an optional IP address list |
| A person who finds the setup page first | Register a passkey | A random setup code with about 39 bits, valid only while data/admins.php does not exist |
| A person who knows a colleague's name | Join as an administrator | An invite code that works once, within 48 hours, and an invite that needs an administrator's passkey |
| A script on another site | Send requests to the tool | The tool's own subdomain, a strict cookie and a CSRF token |
| A site owner with hostile data in their site | Run code through site data | wp-config.php is read as text and never run; output is escaped; database queries are prepared; local file loading is off |
| A site owner who sets WP_DEBUG_LOG to another file | Read that file through the Logs tab | The tool reads and downloads only log files whose real path is inside the site folder |
| A person with a copied login cookie | Use the login | The login ends after 15 minutes without activity and after 1 hour in all cases |

## Remaining risks

- A hacked site that runs PHP on the same hosting account can read or change the tool's files.
- Such a site can usually read the other sites' database settings without the tool.
- A person who takes over a logged-in session can reset passwords and remove administrators until the session ends. That person cannot invite anyone without the administrator's passkey.
- A request that is already running when an administrator is removed can still finish.
- A person with FTP access can change the tool's files, including the administrator list and the change log.
- If a person deletes data/admins.php, the setup opens again for anyone who has the setup code.
- The tool sends no email, so the invite code travels through the channel that the administrator chooses.

The tool stores only public keys. The change log page shows the newest 200 changes. The file data/changelog.php keeps all changes, without passwords or codes. If the tool cannot write the log, it refuses changes and log downloads. Log files can hold personal data, so each download is recorded with the administrator, the site and the file. Removing an administrator cancels the invitations that the person created.

## What was checked

The code had a self-review for common web security risks. No independent security test was done.
