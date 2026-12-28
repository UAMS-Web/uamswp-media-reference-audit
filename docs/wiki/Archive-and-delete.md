# Archive and delete

Deletion is permanent and takes every generated size with it, so the archive is
what makes the decision reversible. Build the zip, download it, then delete.

Deleting skips a file that the last scan found references for, and a file with no
scan result, such as one uploaded after that scan, unless you tick the override
box. Nothing is deleted while a scan is unfinished, override or not: that covers
a scan that is running, was closed partway or stopped with an error.

Gather a set two ways, both under **Archive and delete** on the results screen:

- **Everything matching this filter** : every file the current view, tier,
  decision, and search select, not just the page on screen.
- **A list from somewhere else** : paste attachment IDs, filenames, or URLs, one
  per line or comma separated. Useful when the decision came out of a content
  audit spreadsheet rather than out of this plugin. Entries that match nothing
  are reported back rather than quietly dropped.

One selection holds at most 5,000 files. A filter that matches more gives the
5,000 largest, and a longer pasted list gives the first 5,000 it matched; the
review screen says when that happened.

Either way you land on a review screen: one list, with each file's tier,
decision, note, reference count, and size, plus totals for how many are still
referenced or still attached. Nothing happens until you act on it.

**Build archive** zips the originals in batches over AJAX (a 165 MB selection
will not zip inside one request) and splits the result into parts of about
200 MB, so a failed download costs one part rather than the whole set. Each part
carries a `manifest.csv` listing every file's ID, path in the zip, title, mime
type, upload date, parent, alt text, decision, and note: enough to put a file
back deliberately. Generated image sizes are left out because WordPress rebuilds
those, and on a library of PDFs and video they would be dead weight.

WordPress keeps two files for some images: the upload, and the copy the site
uses. It makes that copy for a very large image (with `-scaled` in its name), for
a photo it turned upright (`-rotated`), and for an image it converted to another
format. Both files go into the archive, in the same part, each with its own line
in the manifest under the same ID, so a part can hold more files than the number
of items the progress line counts. To put a scaled image back at full size, use
the file without `-scaled`.

An image edited in the media library keeps the file from before its first edit,
which **Restore image** uses. That file goes into the archive in the same way.
Versions between the first and the last edit are left out, and deleting the image
removes them for good.

Archives live in `wp-content/uploads/uams-mra-archives/` behind an unguessable
folder name, an `.htaccess` deny, and a capability check on the download itself,
they are never served directly. They are deleted automatically after a day, when
the plugin is deactivated (for a network deactivation, on every site) or
uninstalled, or when you click **Discard this archive**. Adjust the
sizes with `uams_mra_archive_part_bytes` and `uams_mra_archive_step_budget`.

A file that cannot be read is left out of the zip. The progress line and the
**Archive** panel say how many were left out. Check that before deleting: the
archive cannot bring those files back.

Hosts without the PHP `zip` extension get a clear warning on the review screen
instead of a broken button; deletion still works, but take your own backup.

