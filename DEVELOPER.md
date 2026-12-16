# Fisheye Package — Developer Reference

## Gallery defaults: where the admin settings are stored

`admin/admin_fisheye_inc.php` stores the **Default Gallery Display Settings** form in `kernel_config`
(package `fisheye`). New galleries read them back in `FisheyeGallery::verifyGalleryData()` and
`getLayout()`, so the stored names must match exactly:

| Form field | `kernel_config` name | Read by |
|---|---|---|
| `default_gallery_pagination` | `default_gallery_pagination` | `FisheyeGallery::getLayout()` |
| `rows_per_page` | `fisheye_gallery_default_rows_per_page` | `verifyGalleryData()` |
| `cols_per_page` | `fisheye_gallery_default_cols_per_page` | `verifyGalleryData()` |
| `galleriffic_style` | `fisheye_default_galleriffic_style` | admin and edit templates |
| `total_per_page`, `lines_per_page` | same names | admin template |

- The form field names are short; the stored names carry a prefix. Storing a field under its bare name saves
  without error but changes nothing for new galleries.
- **`kernel_config.config_name` holds 40 characters.** `fisheye_gallery_default_galleriffic_style` is 41, so
  saving it raises a string-truncation error; that setting uses the shorter name above. Check the length of
  any new setting name.
- A gallery's own rows and columns are stored in `fisheye_gallery`; the gallery's layout is the
  `gallery_pagination` preference, falling back to the configured default. A registered grid layout
  (`getGridPaginationTypes()`) overwrites rows and columns with its own on every save.
- Posting this form with only some fields switches the omitted checkboxes off (`simple_set_toggle`); test it
  with the complete form.

## Where derived pictures are written
`FisheyeImage::renderThumbnails()` (the thumbnails of a stored picture, called by the Regenerate Thumbnails actions) and `resizeOriginal()` write beside the picture's own file, in the folder the
page reads them from: `branchBesideSource()` gives that folder when the file is under the storage root, and the item's attachment folder (`attachments/<id mod 1000>/<id>/`) otherwise.
`getStorageBranch()`, `getStorageUrl()` and `getStoragePath()` are the legacy lookups used to FIND an existing file; for an item with no owner they give `storage/common/<id>/`, a folder nothing reads, so thumbnail
code must not write there (regenerating used to leave thumbnails in `common` that were never shown). Nothing should be created under `storage/common`.

`FisheyeGallery::expunge()` removes a gallery, its links and the sub-galleries that sit in no other gallery, but not the items in it. Deleting with contents is a plan and then a delete:
`FisheyeGallery::deletePlan( $rootIds, $fromContentId, $forceRoots )` works out, without changing anything, the galleries (the roots and everything below them), the items filed in them that are in no
gallery outside that set (`kept` lists those filed elsewhere, which are only unfiled) and, for a picked item, whether it is also filed elsewhere (`shared`); `FisheyeGallery::deleteTree( $plan )` expunges
the items, then the galleries from the deepest up, each as its own class so a show or season clears its own attachments; `describePlan()` words a plan for a confirm page. `expungeKeepingContents()`
deletes one gallery and leaves what is filed in it. Three pages use them, all requiring `p_fisheye_admin`: the gallery delete on `edit.php` (a choice between 'only this gallery' and 'everything below it', the
second refused for a top-level gallery), and the batch Delete and Remove of `image_order.php`, which are their own confirmed step, apart from the save. fisheyemedia's
managed-gallery delete (`FisheyeManagedGallery::deleteTree()`) calls the same code and adds the file items of project Books.
`FisheyeGallery::structuralIds()` is the set of protected galleries: the content_ids the site config keeps for the base galleries (`fisheyemedia_<role>_gallery`), the Images gallery and its type levels
(`fisheyemedia_<role>_images_gallery`, `fisheyemedia_<role>_images_<types>`, `fisheye_pictures_*`) and the Audio Books and cover shelf galleries; `fisheyemedia_cover_gallery` is a gallery_id setting and is left out. `structuralIn()`
filters a list of content_ids to those and `isStructural()` asks it of one gallery (the Delete icon of `gallery_icons_inc.tpl` and `edit_gallery.tpl` is not drawn for one); the three delete pages refuse before showing a plan, and `deleteTree()` and `expungeKeepingContents()` refuse again themselves.

