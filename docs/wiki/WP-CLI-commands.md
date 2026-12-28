# WP-CLI

The UAMS WordPress hosts have no shell, so these are for local and sandbox work
only. Everything below is also available on the **Media > Media Audit** screen.

```bash
# Scan one site
wp uams-media-audit scan

# Scan every site in a network
wp site list --field=url | xargs -n1 -I% wp uams-media-audit scan --url=%

# Review before acting
wp uams-media-audit list --status=orphaned --limit=200
wp uams-media-audit list --status=unreferenced --format=csv > unreferenced.csv

# See why a specific file is considered in use
wp uams-media-audit why 4821

# Delete, dry run first
wp uams-media-audit delete --status=orphaned --dry-run
wp uams-media-audit delete --status=orphaned --limit=100
```

## Options

| Command | Option | Values | Default |
|---|---|---|---|
| `scan` | `--quiet` | Hides all messages except errors, including the final summary | Off |
| `list` | `--status` | `all`, `orphaned`, `unreferenced`, `unattached`, `weak`, `referenced` | `orphaned` |
| `list` | `--limit` | Most rows, largest files first | 100 |
| `list` | `--format` | `table`, `csv`, `json`, `ids` | `table` |
| `delete` | `--status` | `orphaned`, `unreferenced` | `orphaned` |
| `delete` | `--limit` | Most files in one run, largest first | 500 |
| `delete` | `--dry-run` | Lists what would be deleted and stops | Off |
| `delete` | `--yes` | Skips the confirmation | Off |
| `why` | `<id>` | Attachment ID; lists up to 100 references | Required |

`delete` deletes nothing while a scan is unfinished (`--dry-run` still lists). Run `wp uams-media-audit scan` to
the end first.

