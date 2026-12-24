# Read Cloud health and failures

This guide explains what **Management > Cloud Health** shows, what each error means, and what the plugin does when something fails. The page shows what the collectors last recorded. Opening it never calls a provider.

## Collection and discovery states

**Collection** is the result of the last run that read metrics. **Discovery** is the result of the last run that listed resources. An error class can follow the collection state in parentheses.

| State | Meaning | What to do |
|---|---|---|
| `never` | No run has been recorded. | Check that the account is enabled and that its poller runs. |
| `ok` | Every series that was due was read, or the inventory was stored. | Nothing. |
| `partial` | Some series were read and others were not, or the inventory could not be stored completely. | Read the error class and the Cacti log. |
| `failed` | Nothing was read, or discovery failed. | Read the error class. |
| `budget` | The account's request budget was used up before every series was read. | Raise the budget, collect less often, or enable fewer metrics. |
| `not_due` | Reserved. The collector does not record it. | Nothing. |
| Unknown or stale | The last run is missing, is older than three collection intervals, or started in the future. | Check the poller's schedule and clock. |
| Disabled | The account is disabled. | Enable it to collect again. |

**retry in N s** means that the provider asked for a pause. The collector skips the account until the pause ends.

## Error classes

Provider error text is never shown or stored. Each failure is reduced to one of these classes.

| Class | Causes | What to do |
|---|---|---|
| `auth` | The provider answered 401: the credential is wrong, expired, or revoked. | Replace the credential, then select **Verify**. |
| `permission` | The provider answered 403: the credential lacks a permission. | Add the missing read permission. |
| `throttled` | The provider answered 429, or the account's share of the rate limit is used up. | Wait. If it returns, collect less often. |
| `transient` | The name did not resolve, the connection was refused or timed out, or the provider answered with a 5xx status. | Check DNS and outbound HTTPS from the poller that collects the account, then the provider's status page. |
| `malformed` | The response was not what the provider documents, or was too large. | If it persists, report it with the Cacti log line. |
| `config` | The certificate could not be verified, the provider redirected the request, the credential or vault key could not be read, or the provider is not offered. | Read **Cloud Warnings** and the Cacti log. |

A failed certificate check is `config`, not `transient`, because retrying does not fix it. Look for a TLS-inspecting proxy or an outdated CA store on the poller.

## Data states

**Data** counts cached values by age. The age comes from the provider's timestamp, never from the time of the request.

| State | Meaning | Graphed |
|---|---|---|
| `current` | Within the metric's period, its known publication delay, and one collection interval. | Yes |
| `delayed` | Up to twice that age. | Yes |
| `stale` | Older. | No, a gap |
| `clock_skew` | More than 120 seconds in the future. | No, a gap |
| `never` | No provider timestamp. | No, a gap |
| `budget` | Not read because the request budget was used up. | No, a gap |
| `unknown` | The provider returned no usable value. | No, a gap |

A gap is unknown data. The plugin never fills it with zero.

## Delay between the provider's console and Cacti

A new value passes through three delays: the provider publishes it, the collector reads it at its next run, and the Cacti poller stores it at the next poll. The last two can each add up to one interval. With a five-minute poller and five-minute collection, expect a graph to trail the console by up to ten minutes plus the provider's own delay.

DigitalOcean does not document its publication delay, and this project has not measured it on a live account. The console can also average over a different period, so single points can differ.

## Warnings

- **The vault key file cannot be used** affects every account that stores its credential in the vault. Restore the original key file with its owner and mode. A new key cannot read existing credentials.
- **The credential file cannot be used** affects one account. The message names the failed check. Only Cloud Admin sees it.
- **The collection interval is shorter than the poller interval**, or is not a multiple of it, means the account is collected at the longer interval the message gives.

These checks run on the server that shows the page. A remote poller reads its own copies of the files.

## What happens when something fails

Each case has an automated test. No case was tried against a live provider account.

| Failure | Recorded state | Effect | Test |
|---|---|---|---|
| DNS failure | `failed (transient)` | Cached values age to a gap. The next run retries. | `tests/transport/socket_transport_test.php`, `tests/unit/digital_ocean_driver_test.php` |
| TLS failure | `failed (config)` | Nothing is sent to the server. | `tests/transport/socket_transport_test.php` |
| Provider outage | `failed (transient)` | Same as DNS failure. | `tests/unit/digital_ocean_driver_test.php` |
| Throttling | `failed (throttled)` or `partial (throttled)`, with a retry time | The run stops. The account waits. | `tests/unit/digital_ocean_driver_test.php`, `tests/unit/collector_test.php` |
| Expired or revoked credential | `failed (auth)` | The run stops after the first refusal. | `tests/unit/digital_ocean_driver_test.php` |
| Missing scope | `failed (permission)` or `partial (permission)` | The run stops at the refusal. | `tests/unit/digital_ocean_driver_test.php` |
| Malformed or oversized response | `failed (malformed)` | The response is discarded. | `tests/transport/socket_transport_test.php`, `tests/unit/digital_ocean_driver_test.php` |
| Clock skew | Data `clock_skew`, or Collection **Unknown or stale** | Future values are not graphed. | `tests/unit/freshness_test.php`, `tests/unit/collector_test.php` |
| Interrupted collector | The last recorded state | No partial result is kept. The next run continues. | `tests/integration/lifecycle_test.php` |
| Second collector on a poller | The first run's state | The second exits at once. | `tests/integration/lifecycle_test.php` |
| Missing vault key | `failed (config)` and a warning | No request is sent. | `tests/unit/collector_test.php`, `tests/unit/health_warnings_test.php` |
| Interrupted upgrade | None | The next page load or poll finishes it. | `tests/integration/lifecycle_test.php` |
