# Stapleport Collect for WISECP

**0.1.0 preview · Stapleport Testnet only · independent integration by ZWJKFLC**

Try a one-time USD checkout with free USDSP on chain 78756. This preview leaves the bill unpaid. It cannot settle invoices, activate hosting, add credit, renew services or accept real funds. Use an isolated staging site with provisioning, fulfillment and outgoing mail disabled.

## What has been verified

The module targets the WISECP 5 [payment gateway contract](https://dev.wisecp.com/en/writing-a-payment-gateway). A PHP fixture supplied the documented checkout methods and parameters. Chrome completed a [1.17 USDSP test transfer](https://blockscan-test.stapleport.com/tx/0x25f0f282df0280a2947d1468488e95f5412a1bd88941c3760a3d7b417a829602) through the bundled checkout against the public Collect API and Stapleport Testnet. The receipt stayed confirmed after reload. WISECP installation, settings persistence, checkout rendering and invoice state still need verification on a licensed host.

## Install on staging

1. Use a single HTTPS site at the domain root, 64-bit PHP 8.3 with cURL, JSON and PDO SQLite, and a private writable local directory outside all web roots. Set its permissions to 0700 and ownership to the PHP service user. Expose its absolute canonical path without a trailing slash as the PHP environment variable `SP_WISECP_DIR` to both WISECP and the status endpoint. Each site needs a separate directory.
2. Merge `coremio/modules/Payment/Stapleport/` into the same path on the site and copy `stapleport-test/` next to `coremio/`. Serve its HTML and PHP files directly. Keep the source folder `ui/` off the server. Disable caching and request-header logging for checkout and status pages. Allow the same-origin `X-Stapleport-Status` header. Restrict the staging site to testers.
3. Open the payment gateway settings, select Stapleport Testnet, enter a **public test treasury address** and enable the method. Leave forced currency conversion off. Never enter keys or recovery phrases. Confirm that settings persist before continuing.
4. Start a fresh one-time USD checkout between 0.01 and 99.99 with at most two decimal places. Open the test link and click **Pay with free coins**. An in-memory browser wallet claims free coins and signs one transfer. Keep the tab open until confirmation. Reload and verify the same result. Close the tab and independently check that the WISECP bill remains unpaid and no service was activated. Stop testing if either condition fails.

## Verification and limits

The amount comes from the WISECP checkout total at a test ratio of 1 USDSP per USD. SQLite binds one checkout ID to one amount, treasury, private link and random channel. Opening the link starts a Collect order. The server verifies the pinned chain and contract, destination, asset, order terms, baseline and exact increase at a finalized block. It records `test_paid` locally once. Repeated checks reuse that state. All gateway callbacks return an error.

The link expires after 15 minutes if never opened. Once opened, the Collect deadline applies. The browser polls while open. For changed checkouts, late or partial payments, excess funds or verification failures, stop and inspect the test order before any further action. Never resend based on a timeout. Use a fresh checkout for another test. The link represents a snapshot and can remain usable after WISECP changes or cancels the checkout. There is no live invoice synchronization, background worker or refund processing.

## Privacy and removal

Anyone with a checkout link can view the test amount, destination and status. Keep links private. The server sends the treasury, channel, test asset and amount to api.stapleport.com and checks rpc-test.stapleport.com. Browser wallet operations contact the test RPC and faucet.stapleport.com. Test transfers and addresses are public. The browser stores a submission marker or transaction hash locally. The private SQLite file contains checkout IDs, access tokens, terms and status. Protect it and any backups.

To remove the preview, disable the method and remove the two installed folders. The database remains in the private directory. Removing the public checkout folder also disables existing links.

## Build and support

The prebuilt checkout is included. To rebuild with Node.js 24, run `npm ci && npm test && npm run build` in `ui/`. See LICENSE for GPL version 2, LICENSE-ISC for reused Collect code and THIRD_PARTY.txt for dependency notices.

Use `/ask` in [Collect support on Discord](https://discord.gg/R2mCNM9GgT). Keep private keys, recovery phrases, checkout links and customer details private.
