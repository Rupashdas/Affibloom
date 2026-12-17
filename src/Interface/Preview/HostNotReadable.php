<?php
/**
 * A location's host post the user may not read.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Preview;

use RuntimeException;

/**
 * Thrown by LocationPreviewBuilder for a location in a post the user may not read (HostAccess). The REST route answers
 * 403 `rest_forbidden` and the preview-location ability the same refusal; the message names no post.
 */
final class HostNotReadable extends RuntimeException {}
