<?php
/**
 * Reads a rankings page from NCAA.com (e.g. /rankings/football/fcs/afca-fcs-coaches-poll).
 *
 * No WordPress dependencies so it can be tested on its own.
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'RFSI_TESTING' ) ) {
	exit;
}

class RFSI_Poll_Parser {

	/**
	 * @return array|null {
	 *     title, updated (e.g. "Through Games NOV. 21, 2026"),
	 *     columns (header labels as shown),
	 *     rows: list of { rank, school, first_place, record, points, previous, cells },
	 *     others (string), dropped (string)
	 * } or null when no rankings table was found.
	 */
	public static function parse( $html ) {
		if ( '' === trim( (string) $html ) ) {
			return null;
		}
		$doc  = new DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$xp = new DOMXPath( $doc );

		$table = null;
		foreach ( $xp->query( '//table' ) as $t ) {
			$head = strtoupper( self::text( $t ) );
			if ( false !== strpos( $head, 'RANK' ) && ( false !== strpos( $head, 'SCHOOL' ) || false !== strpos( $head, 'TEAM' ) ) ) {
				$table = $t;
				break;
			}
		}
		if ( ! $table ) {
			return null;
		}

		// Map columns by their header text, so a reordered or extra column doesn't break things.
		$columns = array();
		$map     = array();
		$header  = $xp->query( './/thead//tr', $table );
		$hrow    = $header->length ? $header->item( 0 ) : $xp->query( './/tr', $table )->item( 0 );
		foreach ( $xp->query( './th|./td', $hrow ) as $i => $cell ) {
			$label     = self::text( $cell );
			$columns[] = $label;
			$key       = strtoupper( $label );
			foreach ( array( 'RANK' => 'rank', 'SCHOOL' => 'school', 'TEAM' => 'school', 'RECORD' => 'record', 'POINTS' => 'points', 'PREVIOUS' => 'previous' ) as $needle => $field ) {
				if ( false !== strpos( $key, $needle ) && ! isset( $map[ $field ] ) ) {
					$map[ $field ] = $i;
				}
			}
		}
		if ( ! isset( $map['rank'], $map['school'] ) ) {
			return null;
		}

		$rows = array();
		foreach ( $xp->query( './/tr', $table ) as $tr ) {
			if ( $tr === $hrow || $xp->query( './th', $tr )->length && ! $xp->query( './td', $tr )->length ) {
				continue; // Header rows (the page repeats its header for the sticky version).
			}
			$cells = array();
			foreach ( $xp->query( './td|./th', $tr ) as $cell ) {
				$cells[] = self::text( $cell );
			}
			$rank = isset( $cells[ $map['rank'] ] ) ? $cells[ $map['rank'] ] : '';
			if ( ! preg_match( '/^T?-?\d+$/i', $rank ) ) {
				continue; // Not a ranking row (or another copy of the header).
			}
			$school      = isset( $cells[ $map['school'] ] ) ? $cells[ $map['school'] ] : '';
			$first_place = 0;
			if ( preg_match( '/^(.*?)\s*\((\d+)\)\s*$/', $school, $m ) ) {
				$school      = $m[1];
				$first_place = (int) $m[2];
			}
			$get    = function ( $field ) use ( $map, $cells ) {
				return isset( $map[ $field ], $cells[ $map[ $field ] ] ) ? $cells[ $map[ $field ] ] : '';
			};
			$rows[] = array(
				'rank'        => $rank,
				'school'      => $school,
				'first_place' => $first_place,
				'record'      => $get( 'record' ),
				'points'      => $get( 'points' ),
				'previous'    => $get( 'previous' ),
				'cells'       => $cells,
			);
		}
		if ( ! $rows ) {
			return null;
		}

		// Text around the table: poll date, "Others Receiving Votes", "Dropped Out".
		$area = $table->parentNode;
		$text = preg_replace( '/[ \t\xC2\xA0]+/u', ' ', self::block_text( $area ) );
		$all  = preg_replace( '/[ \t\xC2\xA0]+/u', ' ', self::block_text( $doc->documentElement ) );

		$updated = '';
		if ( preg_match( '/(Through Games [A-Z]{3,5}\.? \d{1,2}, \d{4})/i', $all, $m ) || preg_match( '/((?:Week \d+|Final|Preseason)[^\n]{0,40}\d{4})/i', $text, $m ) ) {
			$updated = trim( $m[1] );
		}
		$others  = preg_match( '/Others Receiving Votes:\s*([^\n]+)/i', $text, $m ) ? trim( $m[1] ) : '';
		$dropped = preg_match( '/Dropped Out:\s*([^\n]+)/i', $text, $m ) ? trim( $m[1] ) : '';

		$title = '';
		$t     = $xp->query( '//title' );
		if ( $t->length ) {
			$title = trim( preg_replace( '/\s*\|.*$/', '', $t->item( 0 )->textContent ) );
			if ( false !== strpos( $title, ' - ' ) ) {
				$title = trim( substr( strrchr( $title, '-' ), 1 ) );
			}
		}

		return array(
			'title'   => $title,
			'updated' => $updated,
			'columns' => $columns,
			'rows'    => $rows,
			'others'  => rtrim( $others, '. ' ),
			'dropped' => rtrim( $dropped, '. ' ),
		);
	}

	private static function text( DOMNode $n ) {
		return trim( preg_replace( '/\s+/u', ' ', html_entity_decode( $n->textContent, ENT_QUOTES, 'UTF-8' ) ) );
	}

	/** Text of a node with a line break after each block element. */
	private static function block_text( DOMNode $n ) {
		$out = '';
		foreach ( $n->childNodes as $c ) {
			if ( $c instanceof DOMText ) {
				$out .= $c->textContent;
			} elseif ( $c instanceof DOMElement ) {
				$tag = strtolower( $c->nodeName );
				if ( in_array( $tag, array( 'script', 'style', 'table', 'noscript' ), true ) ) {
					$out .= "\n";
					continue;
				}
				if ( 'br' === $tag ) {
					$out .= "\n";
					continue;
				}
				$inner = self::block_text( $c );
				$out  .= in_array( $tag, array( 'p', 'div', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'figure', 'figcaption', 'section', 'article', 'header', 'ul', 'ol', 'blockquote' ), true ) ? "\n" . $inner . "\n" : $inner;
			}
		}
		return $out;
	}
}
