<?php
/**
 * XPath helpers for feed node mappings.
 *
 * @package Syndication
 */

/**
 * Class Syndication_XPath
 *
 * A feed's node mapping is a list of XPath expressions, so any client that
 * parses XML needs the same three things: evaluate an expression without
 * throwing, register the site's namespace under one prefix, and log an
 * expression that couldn't be evaluated.
 */
class Syndication_XPath {

	/**
	 * Prefix that XPath expressions use for elements in the site's XML namespace.
	 *
	 * XPath 1.0 has no default namespace, so in a feed declaring xmlns="..." an
	 * unprefixed name such as //item matches nothing; //syn:item does.
	 *
	 * @var string
	 */
	const NAMESPACE_PREFIX = 'syn';

	/**
	 * Evaluate a node mapping's XPath expression, or unwrap its string(...) constant.
	 *
	 * SimpleXMLElement::xpath() doesn't throw: it returns false for an invalid
	 * expression and an empty array when nothing matches.
	 *
	 * @param SimpleXMLElement $context The element to evaluate the expression against.
	 * @param string           $xpath   The XPath expression, or a string(...) constant.
	 * @return string[]|false The matched values, or false if the expression is invalid.
	 */
	public static function evaluate( $context, $xpath ) {
		if ( 'string(' === substr( $xpath, 0, 7 ) ) {
			return array( substr( $xpath, 7, -1 ) );
		}

		$values = $context->xpath( stripslashes( $xpath ) );

		return false === $values ? false : array_map( 'strval', $values );
	}

	/**
	 * Register the site's XML namespace for XPath on an element.
	 *
	 * Registrations don't carry over to the elements xpath() returns, so every
	 * context an expression is evaluated against needs its own.
	 *
	 * @param SimpleXMLElement $element       The element XPath will be evaluated against.
	 * @param string|null      $xml_namespace The site's XML namespace, if any.
	 */
	public static function register_namespace( $element, $xml_namespace ) {
		if ( ! empty( $xml_namespace ) ) {
			$element->registerXPathNamespace( self::NAMESPACE_PREFIX, $xml_namespace );
		}
	}

	/**
	 * Log an XPath expression in the node mapping that couldn't be evaluated.
	 *
	 * @param int    $site_id The ID of the site the node mapping belongs to.
	 * @param string $xpath   The invalid XPath expression.
	 */
	public static function log_invalid( $site_id, $xpath ) {
		// translators: %s: XPath expression from the site's node mapping.
		$message = sprintf( __( 'Invalid XPath expression "%s" in the node mapping', 'push-syndication' ), $xpath );

		Syndication_Logger::log_post_error( $site_id, 'error', $message );
	}
}
