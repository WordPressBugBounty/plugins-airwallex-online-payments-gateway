<?php

namespace Airwallex\Services;

use Airwallex\Account\AccountRepository;
use Airwallex\Account\ClientFactory;
use Airwallex\Account\ConnectedAccount;
use Airwallex\PayappsPlugin\CommonLibrary\Configuration\Init as CommonLibraryInit;
use Airwallex\PayappsPlugin\CommonLibrary\Exception\PermissionException;
use Airwallex\PayappsPlugin\CommonLibrary\Exception\RequestException;
use Airwallex\PayappsPlugin\CommonLibrary\Exception\UnauthorizedException;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\Log as RemoteLog;
use Airwallex\PayappsPlugin\CommonLibrary\Logger\LogSanitizer;
use Throwable;

class LogService {

	const CARD_ELEMENT_TYPE            = 'cardElement';
	const DROP_IN_ELEMENT_TYPE         = 'dropInElement';
	const WECHAT_ELEMENT_TYPE          = 'wechatElement';
	const GOOGLE_EXPRESS_CHECKOUT_TYPE = 'googleExpressCheckout';
	const APPLE_EXPRESS_CHECKOUT_TYPE  = 'appleExpressCheckout';
	const SEVERITY_INFO                = 'info';
	const SEVERITY_WARN                = 'warn';
	const SEVERITY_ERROR               = 'error';

	private const PAYMENT_METHOD_ALIASES = array(
		self::CARD_ELEMENT_TYPE            => 'card',
		self::DROP_IN_ELEMENT_TYPE         => 'apm',
		self::WECHAT_ELEMENT_TYPE          => 'wechatpay',
		self::GOOGLE_EXPRESS_CHECKOUT_TYPE => 'googlepay',
		self::APPLE_EXPRESS_CHECKOUT_TYPE  => 'applepay',
		'main'                             => 'apm',
		'wechat'                           => 'wechatpay',
	);

	private ?string $logDir = null;
	private static ?self $instance = null;

	public static function getInstance(): self {
		if ( ! isset( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function __construct() {
		try {
			if ( defined( 'WC_LOG_DIR' ) ) {
				$this->logDir = (string) WC_LOG_DIR;
			} else {
				$uploadDir    = wp_upload_dir();
				$basedir      = is_array( $uploadDir ) && isset( $uploadDir['basedir'] ) ? (string) $uploadDir['basedir'] : '';
				$this->logDir = $basedir . '/airwallex-logs/';
			}
			$this->logDir = rtrim( $this->logDir, '/\\' ) . '/';
			$this->prepareLogDirectory();
		} catch ( Throwable $e ) {
			$this->logDir = null;
		}
	}

	// Exclusive create ('xb') and flock() are not available through WP_Filesystem.
	// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
	private function prepareLogDirectory() {
		if ( ! @is_dir( $this->logDir ) && ! @wp_mkdir_p( $this->logDir ) ) {
			return;
		}
		$protectionFiles = array(
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'index.php'  => "<?php http_response_code(403); exit;\n",
			'index.html' => '',
		);
		foreach ( $protectionFiles as $name => $content ) {
			$path = $this->logDir . $name;
			if ( @is_file( $path ) ) {
				continue;
			}
			$handle = null;
			try {
				$handle = @fopen( $path, 'xb' );
				if ( false !== $handle ) {
					@fwrite( $handle, $content );
				}
			} catch ( Throwable $e ) {
				// Another request may create the file after the existence check.
				if ( is_resource( $handle ) || ! @is_file( $path ) ) {
					throw $e;
				}
			} finally {
				$this->closeHandle( $handle );
			}
		}
	}

	private function getLogFile( string $level ): string {
		$suffix = hash_hmac( 'sha256', 'airwallex_log', wp_salt() );
		return $this->logDir . 'airwallex-' . $level . '-' . gmdate( 'Y-m-d' ) . '-' . $suffix . '.log';
	}

	public function log( $message, $level = 'debug', $data = null ) {
		$handle = null;
		try {
			if ( null === $this->logDir ) {
				return;
			}
			$path   = $this->getLogFile( $level );
			$handle = @fopen( $path, 'ab' );
			if ( false === $handle || ! @flock( $handle, LOCK_EX | LOCK_NB ) ) {
				return;
			}
			$message = LogSanitizer::message( $message );
			$data    = LogSanitizer::context( $data );
			@fwrite( $handle, '[' . gmdate( 'Y-m-d H:i:s' ) . '] ' . $message . ( null === $data || array() === $data ? '' : ' | ' . wp_json_encode( $data ) ) . "\n" );
			@chmod( $path, 0600 );
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Logging must not interrupt payment processing.
		} finally {
			$this->closeHandle( $handle );
		}
	}

	private function closeHandle( $handle ) {
		try {
			if ( is_resource( $handle ) ) {
				// Closing the stream also releases its lock.
				@fclose( $handle );
			}
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Cleanup failures must not escape the logger.
		}
	}
	// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_chmod

	public function debug( $message, $data = null, $type = 'unknown' ) {
		unset( $type );
		$this->log( $message, 'debug', $data );
	}

	public function warning( $message, $data = null, $type = 'unknown', $eventName = RemoteLog::ON_CONFIGURATION_WARNING ) {
		$this->log( $message, 'warning', $data );
		$this->remoteLog( self::SEVERITY_WARN, $eventName, $message, $data, $type );
	}

	public function error( $message, $data = null, $type = 'unknown', $eventName = RemoteLog::ON_API_REQUEST_ERROR ) {
		$this->log( $message, 'error', $data );
		$this->remoteLog( self::SEVERITY_ERROR, $eventName, $message, $data, $type );
	}

	public static function isRemoteLogActive(): bool {
		return in_array( get_option( 'airwallex_do_remote_logging' ), array( 'yes', 1, true, '1' ), true );
	}

	public static function syncRemoteLoggingSetting(): bool {
		$enabled = self::isRemoteLogActive();
		CommonLibraryInit::getInstance()->updateConfig(
			array(
				'remote_logging_enabled' => $enabled,
			)
		);
		return $enabled;
	}

	public static function normalizePaymentMethod( $type ): string {
		if ( ! is_string( $type ) ) {
			return '';
		}
		$trimmed = trim( $type );
		if ( '' === $trimmed || 'unknown' === strtolower( $trimmed ) ) {
			return '';
		}
		if ( isset( self::PAYMENT_METHOD_ALIASES[ $trimmed ] ) ) {
			return self::PAYMENT_METHOD_ALIASES[ $trimmed ];
		}
		$stripped = preg_replace( '/^airwallex_(?:payments_)?/', '', strtolower( $trimmed ) );
		if ( ! is_string( $stripped ) || '' === $stripped ) {
			return '';
		}
		if ( isset( self::PAYMENT_METHOD_ALIASES[ $stripped ] ) ) {
			return self::PAYMENT_METHOD_ALIASES[ $stripped ];
		}
		return 1 === preg_match( '/^[a-z0-9_]{2,32}$/', $stripped ) ? $stripped : '';
	}

	public static function errorCodeFromThrowable( Throwable $e ): string {
		if ( $e instanceof UnauthorizedException ) {
			return RemoteLog::ERROR_CODE_AUTH_FAILED;
		}
		if ( $e instanceof PermissionException ) {
			return RemoteLog::ERROR_CODE_PERMISSION_DENIED;
		}
		$code = (int) $e->getCode();
		if ( 401 === $code ) {
			return RemoteLog::ERROR_CODE_AUTH_FAILED;
		}
		if ( 403 === $code ) {
			return RemoteLog::ERROR_CODE_PERMISSION_DENIED;
		}
		if ( $code >= 500 && $code < 600 ) {
			return RemoteLog::ERROR_CODE_UPSTREAM_5XX;
		}
		if ( $e instanceof RequestException || ( $code >= 400 && $code < 500 ) ) {
			return RemoteLog::ERROR_CODE_UPSTREAM_4XX;
		}
		$msg = strtolower( $e->getMessage() );
		if ( false !== strpos( $msg, 'timed out' ) || false !== strpos( $msg, 'timeout' ) ) {
			return RemoteLog::ERROR_CODE_UPSTREAM_TIMEOUT;
		}
		if ( false !== strpos( $msg, 'curl error' ) || false !== strpos( $msg, 'could not resolve' ) || false !== strpos( $msg, 'failed to connect' ) || false !== strpos( $msg, 'ssl' ) ) {
			return RemoteLog::ERROR_CODE_NETWORK_ERROR;
		}
		if ( false !== strpos( $msg, 'malformed json' ) || false !== strpos( $msg, 'unexpected response' ) ) {
			return RemoteLog::ERROR_CODE_INVALID_RESPONSE;
		}
		return RemoteLog::ERROR_CODE_INTERNAL_ERROR;
	}

	public static function exceptionMetadata( Throwable $e, array $extra = array() ): array {
		$metadata = $extra;
		if ( ! isset( $metadata['error_code'] ) || '' === (string) $metadata['error_code'] ) {
			$metadata['error_code'] = self::errorCodeFromThrowable( $e );
		}
		$code = (int) $e->getCode();
		if ( ! isset( $metadata['http_status'] ) && $code >= 100 && $code <= 599 ) {
			$metadata['http_status'] = $code;
		}
		return $metadata;
	}

	private static function buildRemoteMetadata( $data = null, $type = '' ): array {
		$metadata = array();
		if ( is_array( $data ) ) {
			$sanitized = LogSanitizer::context( $data );
			if ( is_array( $sanitized ) ) {
				$metadata = $sanitized;
			}
		}
		if ( ! isset( $metadata['payment_method'] ) ) {
			$paymentMethod = self::normalizePaymentMethod( $type );
			if ( '' !== $paymentMethod ) {
				$metadata['payment_method'] = $paymentMethod;
			}
		}
		return $metadata;
	}

	private static function remoteLogOptions( array $metadata = array() ): array {
		$options = array( 'include_trace' => false );
		$current = ClientFactory::current();
		if ( $current instanceof ConnectedAccount && '' !== $current->getAccountId() ) {
			$options['account_id'] = $current->getAccountId();
		} else {
			$accountId = (string) Util::getAccountId();
			if ( '' !== $accountId ) {
				$options['account_id'] = $accountId;
			}
		}
		if ( ! empty( $metadata ) ) {
			$options['metadata'] = $metadata;
		}
		return $options;
	}

	public function remoteLog( $severity, $eventName, $message, $data = null, $type = 'unknown' ) {
		if ( ! self::syncRemoteLoggingSetting() ) {
			return;
		}
		try {
			$summary  = LogSanitizer::message( $message );
			$metadata = self::buildRemoteMetadata( $data, $type );
			$options  = self::remoteLogOptions( $metadata );
			if ( self::SEVERITY_ERROR === $severity ) {
				$resolvedEvent = '' !== (string) $eventName ? (string) $eventName : RemoteLog::ON_API_REQUEST_ERROR;
				RemoteLog::error( $summary, $resolvedEvent, $options );
			} elseif ( self::SEVERITY_WARN === $severity || 'warning' === $severity ) {
				$resolvedEvent = '' !== (string) $eventName ? (string) $eventName : RemoteLog::ON_CONFIGURATION_WARNING;
				RemoteLog::warn( $summary, $resolvedEvent, $options );
			}
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Logging must not interrupt payment processing.
		}
	}

	public static function remoteError( $message, $eventName = RemoteLog::ON_API_REQUEST_ERROR, $data = null, $type = '' ) {
		if ( ! self::syncRemoteLoggingSetting() ) {
			return;
		}
		try {
			$summary       = LogSanitizer::message( $message );
			$metadata      = self::buildRemoteMetadata( $data, $type );
			$resolvedEvent = '' !== (string) $eventName ? (string) $eventName : RemoteLog::ON_API_REQUEST_ERROR;
			RemoteLog::error( $summary, $resolvedEvent, self::remoteLogOptions( $metadata ) );
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Logging must not interrupt payment processing.
		}
	}

	public static function remoteWarn( $message, $eventName = RemoteLog::ON_CONFIGURATION_WARNING, $data = null, $type = '' ) {
		if ( ! self::syncRemoteLoggingSetting() ) {
			return;
		}
		try {
			$summary       = LogSanitizer::message( $message );
			$metadata      = self::buildRemoteMetadata( $data, $type );
			$resolvedEvent = '' !== (string) $eventName ? (string) $eventName : RemoteLog::ON_CONFIGURATION_WARNING;
			RemoteLog::warn( $summary, $resolvedEvent, self::remoteLogOptions( $metadata ) );
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Logging must not interrupt payment processing.
		}
	}

	public static function onPluginActivated( $networkWide = false ) {
		self::recordPluginLifecycle( RemoteLog::ON_PLUGIN_ACTIVATED, (bool) $networkWide );
	}

	public static function onPluginDeactivated( $networkWide = false ) {
		self::recordPluginLifecycle( RemoteLog::ON_PLUGIN_DEACTIVATED, (bool) $networkWide );
	}

	private static function recordPluginLifecycle( $eventName, $networkWide ) {
		try {
			$installationId = self::getInstallationId( $networkWide );
			if ( '' === $installationId ) {
				return;
			}
			$env            = Util::getEnvironment();
			$account        = ( new AccountRepository() )->readDefaultAccount( $env );
			$hasCredentials = $account->hasCredentials();
			$connectionType = $hasCredentials ? 'api_key' : 'none';
			if ( $hasCredentials && ConnectedAccount::CONNECTION_TYPE_FLOW === $account->getConnectionType() ) {
				$connectionType = 'oauth';
			}
			$message = wp_json_encode(
				array(
					'schema_version'             => 1,
					'event_id'                   => wp_generate_uuid4(),
					'installation_id'            => $installationId,
					'occurred_at'                => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'has_configured_credentials' => $hasCredentials,
					'connection_type'            => $connectionType,
					'activation_scope'           => $networkWide ? 'network' : 'site',
				)
			);
			RemoteLog::info(
				(string) $message,
				(string) $eventName,
				array(
					'env'           => $env,
					'account_id'    => $account->getAccountId(),
					'source'        => 'woo_commerce',
					'app_version'   => defined( 'AIRWALLEX_VERSION' ) ? AIRWALLEX_VERSION : '',
					'timeout'       => 1,
					'include_trace' => false,
					'metadata'      => array(
						'php_version'      => PHP_VERSION,
						'platform_version' => wp_json_encode(
							array(
								'woo_version' => defined( 'WC_VERSION' ) ? WC_VERSION : '',
								'wp_version'  => get_bloginfo( 'version' ),
							)
						),
					),
				)
			);
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Telemetry must not prevent activation or deactivation.
		}
	}

	private static function getInstallationId( $networkWide ) {
		$key = 'airwallex_installation_id';
		$id  = $networkWide ? get_site_option( $key, '' ) : get_option( $key, '' );
		if ( ! $id ) {
			if ( $networkWide ) {
				add_site_option( $key, wp_generate_uuid4() );
			} else {
				add_option( $key, wp_generate_uuid4(), '', false );
			}
			$id = $networkWide ? get_site_option( $key, '' ) : get_option( $key, '' );
		}
		return is_string( $id ) ? $id : '';
	}
}
