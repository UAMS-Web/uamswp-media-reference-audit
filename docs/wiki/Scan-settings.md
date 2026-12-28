# Scan settings

**Scan settings** is on **Media > Media Audit**. Save before scanning: most
settings are fixed when a scan starts, but **Extra upload paths** is read while
the scan runs.

| Setting | Default | Range |
|---|---|---|
| Count a custom field that stores only an ID as a reference | On | |
| Count references found in post revisions | On | |
| Category, tag, and taxonomy fields | On | |
| User profile fields | On | |
| Comment fields | On | |
| Other sites in this network (multisite only) | Off | |
| Read the page itself | On | |
| Pages per batch | 3 | 1 to 25 |
| Most pages per scan | 300 | 1 to 5000 |
| Offsite files compared or rewritten per batch | 5 | 1 to 25 |
| Files downloaded per batch | 1 | 1 to 10 |
| Largest file to pull over (MB) | 64 | 1 to 2048 |
| Offsite media: record uploads URLs that point at another site | On | |
| Extra upload paths, one per line | Empty | |
| Batch sizes: Posts | 200 | 10 to 10000 |
| Batch sizes: Meta rows | 2000 | 10 to 10000 |
| Batch sizes: Index | 500 | 10 to 10000 |
| Batch sizes: Results | 200 | 10 to 10000 |

## Who can use the plugin

Both screens, and everything done from them, need the `manage_options` capability.
**Repoint** on the Offsite Media screen also needs `unfiltered_html`.
The [WP-CLI commands](WP-CLI-commands.md) make no capability check.
