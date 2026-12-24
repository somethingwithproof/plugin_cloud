# Check a fresh Cloud installation

Use a disposable Cacti site for this development build. You can check the plugin before adding any cloud accounts or creating a vault key. These checks read local state and make no provider requests.

## Install on a staging site

1. Use Cacti 1.2.31 or later with PHP 8.2 or later and the OpenSSL extension for both the web server and the poller.
2. Copy the plugin into the Cacti tree so that `plugins/cloud/INFO` and `plugins/cloud/setup.php` sit directly under `plugins/cloud/`. Rename the top directory of a GitHub source download to `cloud`.
3. In **Configuration > Plugins**, install and enable **Cloud**. Confirm that the plugin shows as enabled. If it refuses to start, check the Cacti log and the PHP version and extensions used by the web server.
4. Open **Management > Cloud Health** as an administrator. Look for the message “No cloud accounts yet.” A warning about an unusable vault key is expected if you skipped key setup. Resolve it before using vault credentials.

## Check the CLI

Run both commands from the Cacti root as the poller user. The first lists accounts across pollers. The second selects the main poller.

```sh
php plugins/cloud/cli/cloud.php health
php plugins/cloud/cli/cloud.php health --format=json --poller=1
```

Both commands should exit successfully. Expect `No cloud accounts found.` from the first and JSON with `"poller_id": 1` and `"accounts": []` from the second. Check the Cacti log for database errors as well. An empty list alone cannot confirm a successful install.

If accounts appear, check which Cacti database you are using. By default, uninstalling Cloud retains the plugin tables. A reinstall can show previous accounts.

## Check an enabled account

[Read Cloud health and failures](operations.md) explains every state and error class.

Open **Management > Cloud Health** and check **Last Run**. With a five-minute collection interval, a successful report stays current for up to 15 minutes. After that, **Collection** shows **Unknown or stale** and Doctor warns about the account. A missing report or a start time in the future also triggers a warning. Failed runs and provider retry delays keep their own diagnostics.

Check the assigned poller’s schedule and clock. For a remote poller, compare its local report with the one visible on the main server. A stale report alone cannot identify a network outage. After a successful collection, verify that the run time advances and the warning clears.

### After a backward clock correction

Check the last collection and discovery times separately. If the last start is more than one collection interval ahead of the poller clock, the next eligible run can collect again. Discovery uses its own interval. A live lease or a provider retry deadline can still delay recovery. Leave both in place.

The offline collector test uses five-minute collection and hourly discovery. A 300-second correction deferred collection. At 301 seconds the fixture collected the mapped metric without rediscovering. At 3,601 seconds it also refreshed inventory. Repeating the run immediately issued no further requests.

### After an inventory sync failure

If the collector logs `inventory sync incomplete`, check the database and poller logs. The collector keeps the previous inventory and last valid discovery time. The next eligible collection retries discovery after any provider pause. After a successful retry, check that the discovery time advances. A rolled-back update does not count toward retiring a missing resource.

## Before a provider pilot

Review the [credential sources by provider](../README.md#supported-providers) and [installation settings](../README.md#install-and-configure). Preserve any existing vault key. Only create a key for a new vault.

The [live checks](research/provider-facts.md#live-checks) track outstanding provider tests. The plugin includes graph templates only for DigitalOcean. Its pilot is still pending.
