PurgeCloudFlare
===============

## Setup Directions:

Goto System Settings and update the following:

`cloudflare.api_key` = a CloudFlare API token (recommended) or your legacy Global API Key

`cloudflare.email_address` = the email address you use to log in to CloudFlare. Only needed with a Global API Key

### API token permissions

Create the token in CloudFlare under My Profile > API Tokens, limited to the zones this site uses:

- Zone > Zone > Read
- Zone > Cache Purge > Purge
- Zone > Zone Settings > Edit (only if you use development mode)

Please note that PurgeCloudFlare relies on your `http_host` setting to tell CloudFlare which domain/account to clear files from, if you're using multiple contexts they will each need this setting.

Once you have done this, MODX will clear your CloudFlare Cache every time the system-wide cache is cleared, and will clear individual pages (and the parents of the saved page) when they are saved from the MODX manager

## Ignoring a context

If you do not wish PurgeCloudFlare to attempt to clear the CloudFlare cache for a specific context, add a context setting named `cf_skip` and set its value to `1`

## Development mode

You can make MODX automatically enable development mode when clearing the global cache, by creating a context setting of `cloudflare.use_dev` and setting it to 1 on any contexts you wish. (or the system setting, to make it do this by default)

## Building a package

GitHub Actions builds the package and tests it on MODX 2.8 and 3, on every pull request and every push to `master`. Download `purgecloudflare-package` from the run's page and unzip it to get the `.transport.zip`. To install it, upload that file in the MODX manager under Extras > Installer.

To build one by hand, with any MODX 2.8 site:

```
php _build/build.php /path/to/modx
```

The version number is in `_build/build.config.php`.

Created by Jason Carney - DashMedia.com.au
