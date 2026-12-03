<?php
/**
 * XML-RPC receive-side logging callback.
 *
 * @package Syndication
 */

/**
 * Callback that wraps a core XML-RPC post method and logs incoming syndication pushes.
 *
 * IXR_Server resolves a callback registered as `array( $object, $method )` with
 * is_callable(), so this stands in for the `this:wp_newPost` string core registers.
 */
class Syndication_XMLRPC_Incoming_Push {

	/**
	 * The callback being wrapped: a `this:` string, a function name, or an array callable.
	 *
	 * @var string|array
	 */
	private $original;

	/**
	 * Event type: new, update or delete.
	 *
	 * @var string
	 */
	private $event;

	/**
	 * Constructor.
	 *
	 * @param string|array $original The callback being wrapped.
	 * @param string       $event    Event type: new, update or delete.
	 */
	public function __construct( $original, $event ) {
		$this->original = $original;
		$this->event    = $event;
	}

	/**
	 * Call the wrapped method, logging the request when it came from a syndication site.
	 *
	 * @param array $args Arguments sent by the caller.
	 * @return mixed The wrapped method's result.
	 */
	public function handle( $args ) {
		$original = $this->resolve_original();

		if ( $original instanceof IXR_Error ) {
			return $original;
		}

		return Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push( $this->event, $args, $original );
	}

	/**
	 * Resolve a `this:method` registration to a callable once the server exists.
	 *
	 * The xmlrpc_methods filter runs in the server's constructor, before the global is
	 * assigned, so the method name is kept as a string until the request is dispatched.
	 *
	 * @return callable|IXR_Error The callable to run, or an error if it no longer exists.
	 */
	private function resolve_original() {
		if ( ! is_string( $this->original ) || 0 !== strpos( $this->original, 'this:' ) ) {
			return $this->original;
		}

		$method = substr( $this->original, 5 );
		$server = isset( $GLOBALS['wp_xmlrpc_server'] ) ? $GLOBALS['wp_xmlrpc_server'] : null;

		if ( ! is_object( $server ) || ! method_exists( $server, $method ) ) {
			return new IXR_Error( -32601, __( 'The requested XML-RPC method does not exist.', 'push-syndication' ) );
		}

		return array( $server, $method );
	}
}
