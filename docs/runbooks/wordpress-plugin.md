# The WordPress plugin (Trik for WooCommerce)

Code: `integrations/woocommerce` (its README says how to change and test it). API: `apps/api/modules/StorePages/README.md` and the Commerce
module's README, "The WordPress plugin".

## How sellers get it

The release that is live serves it: `https://<app domain>/downloads/trik-woocommerce.zip`, linked from Settings › Stores › WooCommerce. The zip is
built with the seller app from the same commit, always the same bytes for the same files (`node integrations/woocommerce/build.mjs` prints
its SHA-256), so a rollback of the edge also brings back the zip of that release. Sites don't update by themselves: a seller uploads the
new zip over the old one. Older versions keep working; never remove a field or an endpoint they use.

**A new version:** change it in the plugin's header, `TRIK_WC_VERSION` and `Stable tag` (the build refuses when they differ), and add it to the
changelog in `readme.txt`.

## Turning it on for a shop

HQ › Features: `commerce`, `commerce_woocommerce` and `store_pages` for that workspace (`feature-rollout.md`). With `store_pages` off the plugin
says the page isn't open yet; carts from an older key go on arriving.

## When a seller reports a problem

| They see | Usual cause | Do |
|---|---|---|
| "This link doesn't work" in Trik, or the approval is too old | More than 10 minutes, a second tab, or another WordPress user | Press Connect to Trik again |
| "That address points to a private network", or another reason on the approval page | The site isn't public, has no https, or its DNS is wrong | Fix the site first: Trik must be able to call it |
| "This shop is connected to another Trik workspace" | An old workspace | Disconnect the store there |
| Trik's page works, but new orders don't arrive | The site's security plugin or host blocks `/wp-json`, or WooCommerce turned the "Trik: …" webhooks off after failures | HQ › the workspace › the store's health; WooCommerce › Settings › Advanced › Webhooks; connect again registers them again |
| No Confirmation column | The person isn't allowed to manage WooCommerce, the key can't read pages, or the column is hidden in Screen Options | Connect again, or Screen Options |
| "Confirm on WhatsApp" isn't on the thank-you page | Its switch is off, the order isn't cash on delivery, or the number is disconnected | Trik's page in WordPress; the number is checked again every hour, or when that page is opened |

## What it was tried with

WordPress 6.4 with WooCommerce 8.2 on PHP 8.1 (the oldest it claims), and WordPress 7.2 with WooCommerce 11.4 on PHP 8.5, also as a multisite. Raise `Tested up to`
and `WC tested up to` with each new WordPress and WooCommerce it was tried on.

## A key that leaked, or a site that was broken into

1. Disconnect the store in Trik (Settings › Stores, or HQ for the seller): its keys stop at once.
2. In WordPress, delete the REST key "Trik" (WooCommerce › Settings › Advanced › REST API) and change the passwords.
3. The workspace's audit log shows what was done from inside the store: "Confirmation settings changed…", "Confirmation sent again…", "Test message
   sent…", with the key's prefix.
4. Clean the site, then connect again: a new key each time.

To stop it for every shop: HQ › Features › `store_pages` › Emergency off.

## Publishing on WordPress.org (owner, not done)

Until then sellers install it from Trik. Nothing here has been submitted.

1. Make a WordPress.org account for Trik with a company address, and put its name in `readme.txt` › `Contributors`.
2. Check the name: WordPress.org may ask for a slug without "woocommerce" at the start. The plugin's folder is `trik-woocommerce`; the display name may stay.
3. Run the official **Plugin Check** plugin on a test site and fix what it reports.
4. Prepare the pictures: icon 256 × 256, banner 1544 × 500, and screenshots without real customers' data.
5. Submit the zip at wordpress.org/plugins/developers/add, and answer the reviewers by email (days to weeks).
6. Once accepted: publish through their Subversion repository, by hand or a workflow whose password lives in GitHub's environment secrets. Sites then
   update by themselves, so test an update from the version before on a real shop first.
