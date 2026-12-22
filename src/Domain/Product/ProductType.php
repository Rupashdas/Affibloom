<?php
/**
 * What kind of merchant a product's link goes to.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Domain\Product;

/**
 * What kind of merchant a product's link goes to. Amazon is any link to one of the Amazon hosts (the
 * "amazon" type); with an ASIN it is an "Amazon Product".
 */
enum ProductType: string {
	case Other  = 'other';
	case Amazon = 'amazon';
}
