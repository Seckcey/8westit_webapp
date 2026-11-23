# Milepost help catalog

Milepost keeps one index and one `help-manifest.json` in each of
`portal/resources/help/customer/` and `portal/resources/help/staff/`. The
`v0.3.0` release contains 37 customer articles, 27 Milepost guides and 5 Safeharbor desk guides. Both directories sit
outside the web root and ship with the portal. The staff Help page filters Milepost and
Safeharbor desk guides by the signed-in person's role. It also includes every non-legacy
customer guide so staff can help clients. Search uses the same set. A page’s “?” link opens
its guide when the signed-in person can read it. Only signed-in
technicians and administrators can open the page. Customer sessions never receive staff articles.
The release comes from the [8 West help catalog](https://github.com/Seckcey/8_west_help_catalog).

## Sync a release

From the Milepost repository root, use Bash, Python 3 and PHP CLI. This command
downloads the release with an authenticated GitHub CLI.

```sh
bash tools/help/sync-help-catalog.sh --tag v0.3.0
```

For an offline sync, point `--from` at the directory containing
`help-customer-v0.3.0.zip` and `help-staff-v0.3.0.zip`.

```sh
bash tools/help/sync-help-catalog.sh --tag v0.3.0 --from /path/to/release-zips
```

The sync verifies both manifests, exact LF bytes, versions, approvals and audiences
before replacing the whole catalog in one operation. A download also checks the manifests
against the tagged commit on catalog `main`. When upgrading, update the source commit,
version, manifest hashes and expected article counts in `portal/tests/help_catalog_test.php`,
then run `php portal/tests/help_catalog_test.php` with the PHP mbstring extension enabled.
