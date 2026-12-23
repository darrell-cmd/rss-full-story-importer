<?php
/**
 * Pulls the main story and lead image out of an article's HTML.
 *
 * This class has no WordPress dependencies so it can be tested on its own.
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'RFSI_TESTING' ) ) {
	exit;
}

class RFSI_Extractor {

	/** Selectors tried, in order, when no custom selector is set. */
	const AUTO_SELECTORS = array(
		'[itemprop=articleBody]',
		'.sidearm-story-template-text', // Sidearm Sports (most college athletics sites).
		'.entry-content',
		'.post-content',
		'.article-content',
		'.article-body',
		'.story-body',
		'.post-body',
		'.td-post-content',
		'.single-content',
		'article .content',
		'article',
		'main',
		'#content',
	);

	/** Elements that never belong in the imported story. */
	const REMOVE_TAGS = array( 'script', 'style', 'noscript', 'form', 'button', 'input', 'select', 'textarea', 'nav', 'aside', 'header', 'footer', 'svg', 'link', 'meta', 'object', 'embed' );

	/** class/id fragments that mark clutter (share bars, related posts, ads...). */
	const CLUTTER_PATTERN = '/(^|[\s_-])(share|sharing|social|related|newsletter|subscribe|comment|comments|advert|advertisement|ads?|promo|sponsor|sidebar|breadcrumbs?|author-box|byline|tags|post-tags|meta-nav|pagination|jp-relatedposts|sharedaddy|wp-block-buttons|print|print-friendly-story-button)([\s_-]|$)/i';

	/**
	 * @param string $html     Raw HTML of the article page.
	 * @param string $base_url URL the HTML came from (used to fix relative links).
	 * @param string $selector Optional CSS selector for the story container.
	 * @return array { title, content, image, found_with }
	 */
	public static function extract( $html, $base_url, $selector = '' ) {
		$result = array(
			'title'      => '',
			'content'    => '',
			'image'      => '',
			'found_with' => '',
		);

		$doc = self::load( $html );
		if ( ! $doc ) {
			return $result;
		}
		$xpath = new DOMXPath( $doc );

		$result['title'] = self::meta( $xpath, array( 'og:title', 'twitter:title' ) );
		if ( '' === $result['title'] ) {
			$t = $xpath->query( '//title' );
			if ( $t && $t->length ) {
				$result['title'] = trim( $t->item( 0 )->textContent );
			}
		}

		$image = self::meta( $xpath, array( 'og:image:secure_url', 'og:image', 'og:image:url', 'twitter:image', 'twitter:image:src' ) );
		if ( '' === $image ) {
			$l = $xpath->query( '//link[@rel="image_src"]/@href' );
			if ( $l && $l->length ) {
				$image = $l->item( 0 )->nodeValue;
			}
		}

		// Find the story container.
		$node = null;
		if ( '' !== trim( $selector ) ) {
			$node = self::first_match( $xpath, $selector );
			if ( $node ) {
				$result['found_with'] = $selector;
			}
		}
		if ( ! $node ) {
			foreach ( self::AUTO_SELECTORS as $sel ) {
				$candidate = self::first_match( $xpath, $sel, 200 );
				if ( $candidate ) {
					$node                 = $candidate;
					$result['found_with'] = $sel;
					break;
				}
			}
		}
		if ( ! $node ) {
			$node = self::best_by_paragraphs( $xpath );
			if ( $node ) {
				$result['found_with'] = 'paragraph scoring';
			}
		}

		if ( $node ) {
			self::clean( $node, $xpath, $base_url );
			$result['content'] = trim( self::inner_html( $node ) );

			if ( '' === $image ) {
				$img = $xpath->query( './/img[@src]', $node );
				if ( $img && $img->length ) {
					$image = $img->item( 0 )->getAttribute( 'src' );
				}
			}
		}

		$result['image'] = '' !== $image ? self::absolute_url( html_entity_decode( $image ), $base_url ) : '';
		$result['title'] = html_entity_decode( $result['title'], ENT_QUOTES, 'UTF-8' );

		return $result;
	}

	/* ---------------------------------------------------------------- */

	private static function load( $html ) {
		if ( '' === trim( (string) $html ) ) {
			return null;
		}
		$doc  = new DOMDocument();
		$prev = libxml_use_internal_errors( true );
		// The XML prolog makes DOMDocument treat the input as UTF-8.
		$doc->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		return $doc;
	}

	private static function meta( DOMXPath $xpath, array $names ) {
		foreach ( $names as $name ) {
			$q = $xpath->query( sprintf( '//meta[@property="%1$s" or @name="%1$s"]/@content', $name ) );
			if ( $q && $q->length && '' !== trim( $q->item( 0 )->nodeValue ) ) {
				return trim( $q->item( 0 )->nodeValue );
			}
		}
		return '';
	}

	/**
	 * First element matching a CSS selector, optionally requiring a minimum amount of text.
	 */
	private static function first_match( DOMXPath $xpath, $selector, $min_text = 0 ) {
		$xp = self::css_to_xpath( $selector );
		if ( ! $xp ) {
			return null;
		}
		$nodes = @$xpath->query( $xp ); // phpcs:ignore
		if ( ! $nodes ) {
			return null;
		}
		foreach ( $nodes as $n ) {
			if ( strlen( trim( preg_replace( '/\s+/', ' ', $n->textContent ) ) ) >= $min_text ) {
				return $n;
			}
		}
		return null;
	}

	/**
	 * Converts a simple CSS selector to XPath.
	 * Supports: tag, #id, .class, [attr], [attr=value], descendant spaces, child ">", and comma lists.
	 */
	public static function css_to_xpath( $selector ) {
		$parts = array();
		foreach ( explode( ',', $selector ) as $group ) {
			$group = trim( preg_replace( '/\s*>\s*/', ' > ', $group ) );
			if ( '' === $group ) {
				continue;
			}
			$xp    = '';
			$axis  = '//';
			$steps = preg_split( '/\s+/', $group );
			foreach ( $steps as $step ) {
				if ( '>' === $step ) {
					$axis = '/';
					continue;
				}
				if ( ! preg_match( '/^([a-zA-Z][a-zA-Z0-9-]*|\*)?((?:[#.][\w-]+|\[[^\]]+\])*)$/', $step, $m ) ) {
					return null;
				}
				$tag   = ! empty( $m[1] ) ? strtolower( $m[1] ) : '*';
				$preds = '';
				if ( ! empty( $m[2] ) ) {
					preg_match_all( '/([#.])([\w-]+)|\[([\w-]+)(?:\s*([~^$*|]?=)\s*["\']?([^"\'\]]*)["\']?)?\]/', $m[2], $bits, PREG_SET_ORDER );
					foreach ( $bits as $b ) {
						if ( '#' === $b[1] ) {
							$preds .= sprintf( '[@id="%s"]', $b[2] );
						} elseif ( '.' === $b[1] ) {
							$preds .= sprintf( '[contains(concat(" ", normalize-space(@class), " "), " %s ")]', $b[2] );
						} elseif ( ! empty( $b[3] ) ) {
							$attr = $b[3];
							$op   = isset( $b[4] ) ? $b[4] : '';
							$val  = isset( $b[5] ) ? $b[5] : '';
							switch ( $op ) {
								case '':
									$preds .= "[@$attr]";
									break;
								case '*=':
									$preds .= sprintf( '[contains(@%s, "%s")]', $attr, $val );
									break;
								case '^=':
									$preds .= sprintf( '[starts-with(@%s, "%s")]', $attr, $val );
									break;
								default:
									$preds .= sprintf( '[@%s="%s"]', $attr, $val );
							}
						}
					}
				}
				$xp  .= $axis . $tag . $preds;
				$axis = '//';
			}
			$parts[] = $xp;
		}
		return $parts ? implode( ' | ', $parts ) : null;
	}

	/** Fallback: the block whose direct <p> children hold the most text. */
	private static function best_by_paragraphs( DOMXPath $xpath ) {
		$best       = null;
		$best_score = 0;
		foreach ( $xpath->query( '//p' ) as $p ) {
			$parent = $p->parentNode;
			if ( ! $parent || ! ( $parent instanceof DOMElement ) ) {
				continue;
			}
			$score = 0;
			foreach ( $parent->childNodes as $child ) {
				if ( $child instanceof DOMElement && 'p' === strtolower( $child->nodeName ) ) {
					$score += strlen( trim( $child->textContent ) );
				}
			}
			if ( $score > $best_score ) {
				$best_score = $score;
				$best       = $parent;
			}
		}
		return $best_score >= 200 ? $best : null;
	}

	private static function clean( DOMElement $node, DOMXPath $xpath, $base_url ) {
		// Lazy-loaded images often keep the real image inside <noscript>; rescue it first.
		foreach ( iterator_to_array( $xpath->query( './/noscript', $node ) ) as $ns ) {
			if ( false !== stripos( $ns->textContent, '<img' ) ) {
				$prev = $ns->previousSibling;
				while ( $prev && ! ( $prev instanceof DOMElement ) ) {
					$prev = $prev->previousSibling;
				}
				if ( $prev && 'img' === strtolower( $prev->nodeName ) && preg_match( '/src=["\']([^"\']+)/i', $ns->textContent, $m ) ) {
					$prev->setAttribute( 'src', $m[1] );
				}
			}
		}

		foreach ( self::REMOVE_TAGS as $tag ) {
			foreach ( iterator_to_array( $xpath->query( './/' . $tag, $node ) ) as $el ) {
				if ( $el->parentNode ) {
					$el->parentNode->removeChild( $el );
				}
			}
		}

		foreach ( iterator_to_array( $xpath->query( './/*[@class or @id]', $node ) ) as $el ) {
			if ( ! $el->parentNode ) {
				continue;
			}
			$tag = strtolower( $el->nodeName );
			if ( in_array( $tag, array( 'p', 'img', 'figure', 'h1', 'h2', 'h3', 'h4', 'blockquote', 'ul', 'ol', 'li', 'table' ), true ) ) {
				continue;
			}
			$hay = $el->getAttribute( 'class' ) . ' ' . $el->getAttribute( 'id' );
			if ( preg_match( self::CLUTTER_PATTERN, $hay ) ) {
				$el->parentNode->removeChild( $el );
			}
		}

		// The page's own <h1> title would duplicate the WordPress post title.
		foreach ( iterator_to_array( $xpath->query( './/h1', $node ) ) as $h1 ) {
			$h1->parentNode->removeChild( $h1 );
		}

		foreach ( $xpath->query( './/img', $node ) as $img ) {
			foreach ( array( 'data-src', 'data-lazy-src', 'data-original', 'data-orig-file', 'data-lazy' ) as $attr ) {
				$v = $img->getAttribute( $attr );
				if ( '' !== $v && 0 !== strpos( $v, 'data:' ) ) {
					$img->setAttribute( 'src', $v );
					break;
				}
			}
			$src = $img->getAttribute( 'src' );
			if ( '' === $src || 0 === strpos( $src, 'data:' ) ) {
				$img->parentNode && $img->parentNode->removeChild( $img );
				continue;
			}
			$img->setAttribute( 'src', self::absolute_url( $src, $base_url ) );
			foreach ( array( 'srcset', 'sizes', 'data-srcset', 'loading', 'decoding', 'style', 'class', 'id' ) as $attr ) {
				$img->removeAttribute( $attr );
			}
			foreach ( iterator_to_array( $img->attributes ) as $a ) {
				if ( 0 === strpos( $a->name, 'data-' ) ) {
					$img->removeAttribute( $a->name );
				}
			}
		}

		foreach ( $xpath->query( './/a[@href]', $node ) as $a ) {
			$a->setAttribute( 'href', self::absolute_url( $a->getAttribute( 'href' ), $base_url ) );
		}

		// Drop wrappers that ended up empty.
		$changed = true;
		while ( $changed ) {
			$changed = false;
			foreach ( iterator_to_array( $xpath->query( './/div|.//span|.//p|.//section', $node ) ) as $el ) {
				if ( $el->parentNode && '' === trim( $el->textContent ) && 0 === $xpath->query( './/img|.//iframe|.//video', $el )->length ) {
					$el->parentNode->removeChild( $el );
					$changed = true;
				}
			}
		}

		self::paragraphs_from_breaks( $node );
	}

	/**
	 * Some sites separate paragraphs with <br><br> instead of <p> tags.
	 * Wrap those runs of text in real <p> elements so the story looks right in any theme.
	 */
	private static function paragraphs_from_breaks( DOMElement $node ) {
		$block    = '/^(p|div|figure|ul|ol|table|blockquote|h[1-6]|pre|hr|iframe|video|section|aside|dl)$/i';
		$is_blank = function ( $n ) {
			return $n instanceof DOMText && '' === trim( str_replace( "\xC2\xA0", ' ', $n->textContent ) );
		};

		// Only act when the container really uses double line breaks between paragraphs.
		$has_double = false;
		$run        = 0;
		foreach ( $node->childNodes as $c ) {
			if ( $c instanceof DOMElement && 'br' === strtolower( $c->nodeName ) ) {
				if ( ++$run >= 2 ) {
					$has_double = true;
					break;
				}
			} elseif ( ! $is_blank( $c ) ) {
				$run = 0;
			}
		}
		if ( ! $has_double ) {
			return;
		}

		$doc      = $node->ownerDocument;
		$children = iterator_to_array( $node->childNodes );
		$out      = array();
		$p        = null;
		$brs      = 0;
		foreach ( $children as $c ) {
			$node->removeChild( $c );
			if ( $c instanceof DOMElement && 'br' === strtolower( $c->nodeName ) ) {
				$brs++;
				continue;
			}
			if ( $is_blank( $c ) || $c instanceof DOMComment ) {
				continue;
			}
			if ( $c instanceof DOMElement && preg_match( $block, $c->nodeName ) ) {
				$p     = null;
				$brs   = 0;
				$out[] = $c;
				continue;
			}
			if ( $brs >= 2 ) {
				$p = null;
			} elseif ( 1 === $brs && $p ) {
				$p->appendChild( $doc->createElement( 'br' ) );
			}
			$brs = 0;
			if ( ! $p ) {
				$p     = $doc->createElement( 'p' );
				$out[] = $p;
			}
			$p->appendChild( $c );
		}
		foreach ( $out as $el ) {
			$node->appendChild( $el );
		}
	}

	/**
	 * Converts story HTML to plain text: one paragraph per block, separated by a blank line.
	 */
	public static function html_to_text( $html ) {
		$html = preg_replace( '#<(script|style)\b.*?</\1>#is', '', (string) $html );
		$html = preg_replace( '#<figure\b.*?</figure>#is', '', $html ); // Images and their captions.
		$html = preg_replace( '#<img\b[^>]*>#i', '', $html );
		$html = preg_replace( '#<br\s*/?>#i', "\n", $html );
		$html = preg_replace( '#<li\b[^>]*>#i', "\n- ", $html );
		$html = preg_replace( '#</?(p|div|h[1-6]|ul|ol|blockquote|table|tr|section|article|pre|hr|dl|dt|dd)\b[^>]*>#i', "\n\n", $html );
		$html = preg_replace( '#</t[dh]>#i', ' ', $html );
		$text = html_entity_decode( strip_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( array( "\xC2\xA0", "\r" ), array( ' ', '' ), $text );
		$lines = array_map(
			function ( $l ) {
				return trim( preg_replace( '/[ \t]+/', ' ', $l ) );
			},
			explode( "\n", $text )
		);
		$text = implode( "\n", $lines );
		$text = preg_replace( "/\n{3,}/", "\n\n", $text );
		return trim( $text );
	}

	private static function inner_html( DOMNode $node ) {
		$html = '';
		foreach ( $node->childNodes as $child ) {
			$html .= $node->ownerDocument->saveHTML( $child );
		}
		return $html;
	}

	public static function absolute_url( $url, $base ) {
		$url = trim( $url );
		if ( '' === $url || preg_match( '#^(?:[a-z][a-z0-9+.-]*:|\#)#i', $url ) ) {
			return $url; // Already absolute, mailto:, data:, or an anchor.
		}
		$b = parse_url( $base );
		if ( empty( $b['scheme'] ) || empty( $b['host'] ) ) {
			return $url;
		}
		$root = $b['scheme'] . '://' . $b['host'] . ( isset( $b['port'] ) ? ':' . $b['port'] : '' );
		if ( 0 === strpos( $url, '//' ) ) {
			return $b['scheme'] . ':' . $url;
		}
		if ( '/' === $url[0] ) {
			return $root . $url;
		}
		$path = isset( $b['path'] ) ? $b['path'] : '/';
		if ( '?' === $url[0] ) {
			return $root . $path . $url;
		}
		$dir   = preg_replace( '#/[^/]*$#', '/', $path );
		$segs  = explode( '/', $dir . $url );
		$out   = array();
		foreach ( $segs as $s ) {
			if ( '..' === $s ) {
				array_pop( $out );
			} elseif ( '.' !== $s ) {
				$out[] = $s;
			}
		}
		$joined = implode( '/', $out );
		return $root . ( '/' === substr( $joined, 0, 1 ) ? '' : '/' ) . $joined;
	}
}
