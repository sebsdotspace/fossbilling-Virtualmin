# FOSSBilling-Virtualmin Server Manager

> Last tested with FOSSBilling v0.6.22. Compatibility with v0.8.9 has not been
> verified through an integration test.

## Development status

This module is in an early testing and evaluation phase and is not ready for
production use. Testers familiar with Virtualmin are welcome to validate its
functions and report issues in this repository.

## Installation (testing only)

Copy `library/Server/Manager/Virtualmin.php` to
`src/library/Server/Manager/Virtualmin.php` in your FOSSBilling installation.

## Background provisioning

On cores with resumable hosting support, checkout queues eligible activations
automatically. The FOSSBilling job queue must be running. Older cores continue
to provision synchronously.

If a creation request is interrupted, inspect the domain and user in Virtualmin.
Approve a retry only after the request has settled and the account is absent.
If the account exists, reconcile it manually. An existing domain alone does
not prove ownership.

## Optional plan import

The admin module targets the Doctrine-based FOSSBilling development branch.
It requires the matching adapter and is incompatible with the older module API in 0.8.9.

1. Copy `modules/Virtualmin` to `src/modules/Virtualmin` and activate the extension.
2. Configure an active Virtualmin server with HTTPS.
3. Open **Extensions → Virtualmin Plans** with server and hosting plan management permissions.
4. Select a server, review its TLS setting and click **Load plans**. Choose a plan, edit the suggested FOSSBilling name if needed and select **Import plan**.

Import copies the reported server quota, bandwidth, mailbox and database limits.
Non-alias servers map to addon domains and alias servers to parked domains, each
capped by the shared domain limit. Virtualmin does not report separate FTP or
DNS subdomain counts. Unavailable values are blank on new plans.

Use **Refresh limits** beside an imported plan to update its reported limits.
This preserves the local name, additional parameters and unreported fields.
The original
server ID and remote name are stored as `virtualmin_server_id` and `virtualmin_plan`
in its additional parameters. Renaming the local plan preserves this association.
For standard hosting, Virtualmin supplies
features and limits at creation and when changing packages. The adapter uses
`virtualmin_plan` when present and otherwise matches the local plan name.
Select the corresponding Virtualmin server in the product configuration.
The import records the server ID but does not change the product's server.
Reseller provisioning remains separate.

### TLS verification

Select a server in **Virtualmin Plans** to change its TLS verification mode.
The setting applies to all HTTPS requests made by this adapter for that server.

- **Strict** (default) verifies the hostname and certificate chain. If an intermediate
  is missing, the adapter tries up to three public HTTP or HTTPS issuer URLs from
  certificate metadata, without credentials or redirects. Downloads must chain to
  the local trust store. APCu caches issuer certificates for a day when available.
- **Accept any certificate** also permits expired, self-signed and mismatched
  certificates. This disables server authentication and can expose API credentials
  and account data to an impersonator. Use only in isolated test environments.

## Acknowledgements

This module continues the work of the original FOSSBilling Virtualmin server manager, based on the now-archived [NerdByte Labs fork](https://github.com/NerdByte-Labs/Virtualmin).
Thanks to the original authors and everyone who contributed to both projects.
