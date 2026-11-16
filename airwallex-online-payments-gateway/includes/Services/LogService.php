<?php

namespace Airwallex\Services;

use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\Log as RemoteLog;
use Throwable;

class LogService {

	const CARD_ELEMENT_TYPE            = 'cardElement';
	const DROP_IN_ELEMENT_TYPE         = 'dropInElement';
	const WECHAT_ELEMENT_TYPE          = 'wechatElement';
	const GOOGLE_EXPRESS_CHECKOUT_TYPE = 'googleExpressCheckout';
	const APPLE_EXPRESS_CHECKOUT_TYPE  = 'appleExpressCheckout';
	const ON_PROCESS_WEBHOOK_ERROR     = 'onProcessWebhookError';
	const ON_PAYMENT_CONFIRMATION_ERROR = 'onPaymentConfirmationError';
	const ON_PAYMENT_INTENT_CREATE_ERROR = 'onPaymentIntentCreateError';
	const SEVERITY_INFO = 'info';
	const SEVERITY_WARN = 'warn';
	const SEVERITY_ERROR = 'error';

	private $logDir;
	private static $instance;

	public static function getInstance() {
		if ( ! isset( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function __construct() {
		try {
			if ( defined( 'WC_LOG_DIR' ) ) {
				$this->logDir = WC_LOG_DIR;
			} else {
				$uploadDir = wp_upload_dir();
				$this->logDir = $uploadDir['basedir'] . '/airwallex-logs/';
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
			'.htaccess' => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'index.php' => "<?php http_response_code(403); exit;\n",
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

	private function getLogFile( $level ) {
		$suffix = hash_hmac( 'sha256', 'airwallex_log', wp_salt() );
		return $this->logDir . 'airwallex-' . $level . '-' . gmdate( 'Y-m-d' ) . '-' . $suffix . '.log';
	}

	public function log( $message, $level = 'debug', $data = null ) {
		$handle = null;
		try {
			if ( null === $this->logDir ) {
				return;
			}
			$path = $this->getLogFile( $level );
			$handle = @fopen( $path, 'ab' );
			if ( false === $handle || ! @flock( $handle, LOCK_EX | LOCK_NB ) ) {
				return;
			}
			@fwrite( $handle, '[' . gmdate( 'Y-m-d H:i:s' ) . '] ' . $message . ' | ' . wp_json_encode( $data ) . "\n" );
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
		$this->log( $message, 'debug', $data );
		$this->remoteLog(self::SEVERITY_INFO, 'wp_info', $message, $data, $type);
	}

	public function warning( $message, $data = null, $type = 'unknown' ) {
		$this->log( '⚠ ' . $message, 'debug', $data );
		$this->log( $message, 'warning', $data );
		$this->remoteLog(self::SEVERITY_WARN, 'wp_warning', $message, $data, $type);
	}

	public function error( $message, $data = null, $type = 'unknown' ) {
		$this->log( '💣 ' . $message, 'debug', $data );
		$this->log( $message, 'error', $data );
		$this->remoteLog(self::SEVERITY_ERROR, 'wp_error', $message, $data, $type);
	}

	public static function isRemoteLogActive() {
		return in_array( get_option( 'airwallex_do_remote_logging' ), array( 'yes', 1, true, '1' ), true );
	}

	public function remoteLog($severity, $eventName, $message, $data, $type) {
		$dataStr = "";
		if (is_string($data)) {
			$dataStr = $data;
		} else if (is_array($data)) {
			$dataStr = json_encode($data, JSON_UNESCAPED_UNICODE);
		}
		$fullMessage = $type . "\n" . $message . "\n" . $dataStr;

		if (self::isRemoteLogActive()) {
			if ($severity === self::SEVERITY_ERROR) {
				RemoteLog::error($fullMessage, $eventName);
			} else {
				RemoteLog::info($fullMessage, $eventName);
			}
		}
	}
}
