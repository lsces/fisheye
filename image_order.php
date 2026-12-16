<?php
/**
 * @version $Header$
 * @package fisheye
 * @subpackage functions
 */

/**
 * required setup
 */
namespace Bitweaver\Fisheye;

require_once '../kernel/includes/setup_inc.php';
use Bitweaver\KernelTools;
use Bitweaver\Liberty\LibertyBase;

// FISHEYEIMAGE_CONTENT_TYPE_GUID (used by image_order.tpl to tell a real image apart from a
// sub-gallery/show/season item) is only ever defined as a side effect of FisheyeImage.php being
// autoloaded - which never happens on its own at a gallery level whose own items are galleries
// themselves (e.g. the top-level "TV Shows" gallery, whose mItems are FisheyeProgram, not
// FisheyeImage). Require it directly so the constant always exists here regardless of what kind
// of gallery is being ordered.
require_once __DIR__.'/includes/classes/FisheyeImage.php';

global $gBitSystem;

include_once FISHEYE_PKG_INCLUDE_PATH.'gallery_lookup_inc.php';

if( $gBitSystem->isPackageActive( 'gatekeeper' ) ) {
	global $gGatekeeper;
	$gBitSmarty->assign( 'securities', $gGatekeeper->getSecurityList( $gBitUser->mUserId ) );
}

// Ensure the user has the permission to create new image galleries
$gContent->verifyUpdatePermission();

// Batch Delete and Remove are their own step, apart from the save: administrators only, and what would go is listed and confirmed first.
// Delete removes every picked item (a gallery with what is filed only in it); Remove only unfiles a picked item that is also in another gallery, or a picked
// gallery, and deletes the rest - the same meaning the two choices always had.
$batchCommand = explode( ':', (string)( $_REQUEST['batch_command'] ?? '' ) )[0];
if( in_array( $batchCommand, [ 'delete', 'remove' ], true ) && ( !empty( $_REQUEST['save_order'] ) || !empty( $_REQUEST['batch_ids'] ) ) ) {
	$gContent->hasUserPermission( 'p_fisheye_admin', true );
	$picked = !empty( $_REQUEST['batch_ids'] ) ? explode( ',', (string)$_REQUEST['batch_ids'] ) : (array)( $_REQUEST['batch'] ?? [] );
	$picked = array_values( array_unique( array_filter( array_map( 'intval', $picked ) ) ) );
	// only what is really filed in this gallery, whatever the form said
	$picked = $picked ? array_map( 'intval', $gContent->mDb->getCol( "SELECT `item_content_id` FROM `".BIT_DB_PREFIX."fisheye_gallery_image_map` WHERE `gallery_content_id`=? AND `item_content_id` IN ( ".implode( ',', array_fill( 0, count( $picked ), '?' ) )." )", array_merge( [ $gContent->mContentId ], $picked ) ) ?: [] ) : [];
	$backUrl = FISHEYE_PKG_URL.'image_order.php?gallery_id='.$gContent->getField( 'gallery_id' );
	if( !$picked ) {
		$_SESSION['image_order_feedback'] = [ 'error' => [ KernelTools::tra( 'Nothing was picked to delete.' ) ] ];
		KernelTools::bit_redirect( $backUrl );
	}
	// a gallery that is part of the site structure is neither deleted nor taken out of its place from here
	if( $held = FisheyeGallery::structuralIn( $picked ) ) {
		$picked = array_values( array_diff( $picked, $held ) );
		$_SESSION['image_order_feedback'] = [ 'error' => [ count( $held ).' '.KernelTools::tra( 'of the picked galleries are part of the site structure and were left alone.' ) ] ];
		if( !$picked ) {
			KernelTools::bit_redirect( $backUrl );
		}
	}
	$fromId = (int)$gContent->mContentId;
	if( $batchCommand === 'delete' ) {
		$unfile = [];
		$plan = FisheyeGallery::deletePlan( $picked, $fromId, true );
	} else {
		// a picked gallery, or an item also filed in another gallery, is only taken out of this one
		$galleryIds = array_keys( FisheyeGallery::galleryTree() );
		$unfile = array_values( array_unique( array_merge(
			array_values( array_intersect( $picked, $galleryIds ) ),
			FisheyeGallery::deletePlan( $picked, $fromId, false )['shared']
		) ) );
		$plan = FisheyeGallery::deletePlan( array_values( array_diff( $picked, $unfile ) ), $fromId, false );
	}
	if( FisheyeGallery::structuralIn( $plan['galleries'] ) ) {
		$_SESSION['image_order_feedback'] = [ 'error' => [ KernelTools::tra( 'A gallery below the picked ones is part of the site structure, so nothing was deleted.' ) ] ];
		KernelTools::bit_redirect( $backUrl );
	}
	if( empty( $_REQUEST['confirm'] ) ) {
		$lines = FisheyeGallery::describePlan( $plan );
		if( $unfile ) {
			$lines[] = '<strong>'.count( $unfile ).' '.KernelTools::tra( 'taken out of this gallery only, not deleted' ).'</strong>';
		}
		$gBitSystem->confirmDialog( [ 'gallery_id' => $gContent->getField( 'gallery_id' ), 'batch_command' => $batchCommand, 'batch_ids' => implode( ',', $picked ) ], [
			'warning' => ( $batchCommand === 'delete' ? KernelTools::tra( 'Delete the picked items from' ) : KernelTools::tra( 'Remove the picked items from' ) ).' '.htmlspecialchars( $gContent->getTitle() ).' ('.count( $picked ).' '.KernelTools::tra( 'picked' ).'). '.KernelTools::tra( 'This is what would go' ).':',
			'confirm_item' => '<ul><li>'.implode( '</li><li>', $lines ).'</li></ul>',
			'error' => KernelTools::tra( 'This cannot be undone!' ),
		] );
	}
	foreach( $unfile as $contentId ) {
		$gContent->removeItem( $contentId );
	}
	$done = FisheyeGallery::deleteTree( $plan );
	$_SESSION['image_order_feedback'] = $done['errors']
		? [ 'error' => $done['errors'] ]
		: [ 'success' => [ $done['galleries'].' '.KernelTools::tra( 'galleries and' ).' '.$done['items'].' '.KernelTools::tra( 'items deleted' ).', '.count( $unfile ).' '.KernelTools::tra( 'taken out of this gallery' ).'.' ] ];
	KernelTools::bit_redirect( $backUrl );
}

if (!empty($_REQUEST['cancel'])) {
	header( 'Location: '.$gContent->getDisplayUrl() );
	die;
} elseif (!empty($_REQUEST['save_order'])) {
	// A big gallery (a few hundred films) is saved item by item - give it the time it needs.
	set_time_limit( 300 );
	// The whole gallery, not just the first page of it: the reorder and the 'did the whole form arrive' check both need every item.
	// page -1 means 'every item'; the offset is forced to 0 because prepGetList() works it out as (page - 1) * max_records, which for -1 / -1 is +2 and skipped
	// the first two items of the gallery on every run.
	$loadHash = [ 'page' => -1, 'offset' => 0, 'max_records' => -1, 'refresh' => true ];
	$gContent->loadImages( $loadHash );
	// PHP drops every form field past max_input_vars without a word, so a long gallery used to be saved for its first few dozen items only.
	// A form that arrives short is refused whole rather than half saved; the 'reorder everything' options below do not depend on the form.
	$postedItems = count( (array)( $_REQUEST['imagePosition'] ?? [] ) );
	$galleryItems = count( (array)$gContent->mItems );
	if( empty( $_REQUEST['reorder_gallery'] ) && $postedItems < $galleryItems ) {
		$_SESSION['image_order_feedback'] = [ 'error' => [ sprintf( KernelTools::tra( 'Only %d of this gallery\'s %d items arrived from the form (PHP max_input_vars is %s), so nothing was saved. Raise max_input_vars, or use the Reorder Gallery option, which does not need the form.' ), $postedItems, $galleryItems, ini_get( 'max_input_vars' ) ) ] ];
		KernelTools::bit_redirect( FISHEYE_PKG_URL.'image_order.php?gallery_id='.$gContent->getField( 'gallery_id' ) );
	}
	if( !empty( $_REQUEST['batch'] ) ) {
		// flip so we can do instant hash lookup
		$batchCon = array_flip( $_REQUEST['batch'] );
		// increment the first element from 0 to 1 (element 0 index before flip) so any conditional tests will pass, particularly in the .tpl
		$batchCon[key($batchCon)]++;
		$gBitSmarty->assign( 'batchEdit', $batchCon );
	}

	if( !empty( $_REQUEST['is_favorite'] ) ) {
		// flip so we can do instant hash lookup
		$favoriteCon = array_flip( $_REQUEST['is_favorite'] );
		// increment the first element from 0 to 1 (element 0 index before flip) so any conditional tests will pass, particularly in the .tpl
		$favoriteCon[key($favoriteCon)]++;
	}

	$gContent->loadImages();

	$feedback = null;

	if( !empty( $_REQUEST['reorder_gallery'] ) ) {
		switch( $_REQUEST['reorder_gallery'] ){
			case 'photo_date':
				foreach( array_keys( $gContent->mItems ) as $imageId ) {
					$reorder[$gContent->mItems[$imageId]->mContentId] = $gContent->mItems[$imageId]->mInfo['event_time'];
				}
				break;
			case 'upload_date':
				foreach( array_keys( $gContent->mItems ) as $imageId ) {
					$reorder[$gContent->mItems[$imageId]->mContentId] = $gContent->mItems[$imageId]->mInfo['created'];
				}
				break;
			case 'caption':
				foreach( array_keys( $gContent->mItems ) as $imageId ) {
					$reorder[$gContent->mItems[$imageId]->mContentId] = $gContent->mItems[$imageId]->mInfo['title'];
				}
				break;
			case 'file_name':
				foreach( array_keys( $gContent->mItems ) as $imageId ) {
					$reorder[$gContent->mItems[$imageId]->mContentId] = $gContent->mItems[$imageId]->mInfo['file_name'];
				}
				break;
			case 'random':
				foreach( array_keys( $gContent->mItems ) as $imageId ) {
					$reorder[$gContent->mItems[$imageId]->mContentId] = rand( 0, 9999999 );
				}
				break;
		}

		natcasesort( $reorder );
		$sortPos = 10;
		foreach( $reorder as $conId => $sortVal ) {
			$newOrder[$conId] = $sortPos;
			$sortPos += 10;
		}
	}

	if( !empty( $gContent->mItems ) ) {
		foreach( array_keys( $gContent->mItems ) as $itemConId ) {
			if( $gContent->mItems[$itemConId]->getField( 'is_favorite' ) && empty( $favoriteCon[$itemConId] ) ) {
				$gBitUser->expungeFavorite( $itemConId );
			} elseif( !$gContent->mItems[$itemConId]->getField('is_favorite') && !empty( $favoriteCon[$itemConId] ) ) {
				$gBitUser->storeFavorite( $itemConId );
			}
		}
	}

	$positions = (array)( $_REQUEST['imagePosition'] ?? [] );
	// 'Reorder gallery' sorts the whole gallery: every item gets its new place, whether or not its form fields arrived.
	foreach( array_keys( (array)( $newOrder ?? [] ) ) as $orderedId ) {
		$positions[$orderedId] ??= $newOrder[$orderedId];
	}
	foreach( $positions as $contentId => $newPos ) {
		if( $galleryItem = LibertyBase::getLibertyObject( $contentId ) ) {
			$galleryItem->load();
			if( isset( $batchCon[$contentId] ) ) {
				if( !empty( $_REQUEST['batch_command'] ) ) {
					@list( $batchCommand, $batchParam ) = @explode( ':', $_REQUEST['batch_command'] );
					switch( $batchCommand ) {
						case 'rotate':
							if( is_a( $galleryItem, '\Bitweaver\Fisheye\FisheyeImage' ) ) {
								$galleryItem->rotateImage( $batchParam );
								$feedback['success'] = KernelTools::tra( "Images rotated" );
							}
							break;
						case 'thumbnail':
							// a gallery regenerates the thumbnails of what it holds; an image (a PDF, a picture) its own, drawn now
							if( method_exists( $galleryItem, 'generateGalleryThumbnails' ) ) {
								$galleryItem->generateGalleryThumbnails();
								$feedback['success'] = KernelTools::tra( "Thumbnail regeneration queued" );
							} elseif( method_exists( $galleryItem, 'generateThumbnails' ) ) {
								$galleryItem->generateThumbnails( null, true );
								$feedback['success'] = KernelTools::tra( "Thumbnails regenerated" );
							}
							break;
						case 'rereadtext':
							// an item that holds its own PDF or epub (a Book of the fisheyemedia package) reads the text of the file again; a file is read whole, so a press does 20 at most
							if( method_exists( $galleryItem, 'rereadText' ) ) {
								$reread ??= [ 'stored' => 0, 'none' => 0, 'nofile' => 0, 'skipped' => 0 ];
								if( array_sum( $reread ) - $reread['skipped'] >= 20 ) {
									$reread['skipped']++;
								} else {
									$reread[$galleryItem->rereadText()['status']]++;
								}
								$feedback['success'] = KernelTools::tra( "Text re-read" ).': '.$reread['stored'].' '.KernelTools::tra( "stored" ).', '.$reread['none'].' '.KernelTools::tra( "still without text" )
									.( $reread['nofile'] ? ', '.$reread['nofile'].' '.KernelTools::tra( "without a file" ) : '' )
									.( $reread['skipped'] ? ', '.$reread['skipped'].' '.KernelTools::tra( "left for the next press (20 at a time)" ) : '' );
							}
							break;
						case 'grayscale':
							$galleryItem->convertColorspace( 'grayscale' );
							break;
						case 'security':
							$storageHash['security_id'] = $batchParam;
							$feedback['success'] = KernelTools::tra( "Items security assigned" );
							break;
						case 'gallerymove':
							if( empty( $destGallery ) ) {
								$destGallery = new FisheyeGallery( null, $batchParam );
								$destGallery->load();
							}
							if( $batchParam != $contentId ) {
								$gContent->removeItem( $contentId );
							}
						case 'gallerycopy':
							if( empty( $destGallery ) ) {
								$destGallery = new FisheyeGallery( null, $batchParam );
								$destGallery->load();
							}
							if( $destGallery->addItem( $contentId ) ) {
								$feedback['success'][] = $galleryItem->getTitle().' '.KernelTools::tra( "added to" ).' '.$destGallery->getTitle();
							} else {
								$feedback['error'][] = $galleryItem->getTitle().' '.KernelTools::tra( "could not be added to" ).' '.$destGallery->getTitle();
							}
							break;
						case 'filenametoimagename':
							$renameHash = [];
							if( !empty( $galleryItem->mInfo['filename'] ) ) {
								$renameHash['title'] = KernelTools::file_name_to_title( $galleryItem->mInfo['filename'] );
								$galleryItem->store( $renameHash );
								// update to prevent renaming value in text input
								$_REQUEST['image_title'][$contentId] = $renameHash['title'];
							}
							break;
					}
				}
			}
			if( is_object( $galleryItem ) ) {
				if( !empty( $_REQUEST['batch_security_id'] ) ) {
				}
				// if we are reordered, that takes precident
				$newPos = preg_replace( '/[^\d\.]/', '', !empty( $newOrder[$contentId] ) ? $newOrder[$contentId] : $newPos);

				if( isset( $_REQUEST['image_title'][$contentId] ) && $galleryItem->mInfo['title'] != $_REQUEST['image_title'][$contentId] ) {
					$storageHash = [ 'title' => $_REQUEST['image_title'][$contentId] ];
					// make sure we don't delete the 'data' field on en masse title updating
					$storageHash['edit'] = $galleryItem->getField( 'data' );
				}
				if( !empty( $storageHash ) ) {
					$galleryItem->store($storageHash);
				}
				if( method_exists( $galleryItem, 'updatePosition' ) ) {
					$galleryItem->updatePosition($gContent->mContentId, $newPos);
				}
			}
		}
		unset( $storageHash );
	}

	if ($gContent->storeGalleryThumbnail($_REQUEST['gallery_preview_content_id'])) {
		$gContent->mInfo['preview_content_id'] = $_REQUEST['gallery_preview_content_id'];
	}

	$_SESSION['image_order_feedback'] = $feedback;

	// Redirect so reload does not cause double-batch processing
	KernelTools::bit_redirect( FISHEYE_PKG_URL.'image_order.php?gallery_id='.$gContent->getField( 'gallery_id' ) );
}

if( !empty( $_SESSION['image_order_feedback'] ) ) {
	$feedback = $_SESSION['image_order_feedback'];
	unset( $_SESSION['image_order_feedback'] );
}

// Get a list of usable galleries
$listHash = [
	'user_id'       => $gBitUser->mUserId,
	'page'			=> -1,
	'max_records'   => -1,
	'no_thumbnails' => true,
	'sort_mode'     => 'title_asc',
	'show_empty'    => true,
	'offset'		=> 0,
];
// modify listHash according to global preferences
if( $gBitSystem->isFeatureActive( 'fisheye_show_all_to_admins' ) && $gBitUser->hasPermission( 'p_fisheye_admin' ) ) {
	unset( $listHash['user_id'] );
} elseif( $gBitSystem->isFeatureActive( 'fisheye_show_public_on_upload' ) ) {
//	$listHash['show_public'] = true;
}
$galleryList = $gContent->getList( $listHash );
// Same-titled galleries under different parents are now a real, expected shape (e.g. every
// artist's own "Compilation"/"Studio"/"Live" nested gallery) - a bare title list here would be
// genuinely ambiguous (found live: Bob Marley's and Diana Ross's own "Compilation" galleries
// were indistinguishable in this picker), so each row gets its own immediate parent
// title as a qualifier, same one-level lookup load_album.php's own folder resolution already uses.
foreach( $galleryList as $galleryId => &$galleryRow ) {
	$parentGalleries = $gContent->getParentGalleries( $galleryRow['content_id'] );
	$galleryRow['parentTitle'] = $parentGalleries ? current( $parentGalleries )['title'] : null;
}
unset( $galleryRow );
// The database sorts by raw bytes, so 'HMS Ship' came before 'Harbour'; the picker is ordered here ignoring case, as the reorder options above are.
uasort( $galleryList, fn( $a, $b ) => strnatcasecmp( (string)$a['title'], (string)$b['title'] ) ?: strnatcasecmp( (string)( $a['parentTitle'] ?? '' ), (string)( $b['parentTitle'] ?? '' ) ) );
$gBitSmarty->assign( 'galleryList', $galleryList );
$gContent->loadImages( $listHash );
if ( !empty( $feedback ) ) {
	$gBitSmarty->assign('formfeedback', $feedback);
}

$gBitSystem->display( 'bitpackage:fisheye/image_order.tpl', KernelTools::tra( 'Edit Gallery Images' ).': '.$gContent->getTitle() , [ 'display_mode' => 'display' ] );
