Go to System Settings and update the following:

cloudflare.api_key = a CloudFlare API token (recommended) or your legacy Global API Key

cloudflare.email_address = the email address you use to log in to CloudFlare. Only needed with a Global API Key

API token permissions

Create the token in CloudFlare under My Profile > API Tokens, limited to the zones this site uses:

- Zone > Zone > Read
- Zone > Cache Purge > Purge
- Zone > Zone Settings > Edit (only if you use development mode)

Optional context/system settings

cf_skip = 1; ignore this context when clearing global cache

cloudflare.use_dev = 1; enable CloudFlare Development mode when clearing the global cache

Please note that PurgeCloudFlare relies on your http_host setting to tell CloudFlare which domain/account to clear files from, if you're using multiple contexts they will each need this setting.

Ignoring a context: if you do not wish PurgeCloudFlare to attempt to clear the CloudFlare cache for a specific context, add a context setting named 'cf_skip' and set its value to 1

Once you have done this, MODX will clear your CloudFlare Cache every time the system-wide cache is cleared, and will clear individual pages when they are saved from the MODX manager

UPDATE: Saving a page will also clear the parents of the saved page (not doing this was confusing many of our clients, so I'd assume you were having similar issues with your own)

Installation Instructions

Install via Package Manager, or grab the static files from our GitHub Repo feel free to report bugs