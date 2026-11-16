<?php
namespace Airwallex\Controllers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Airwallex\Account\AccountRepository;
use Airwallex\Account\ConnectedAccount;
use Airwallex\Services\LogService;
use Airwallex\Services\CacheService;
use Airwallex\Services\Util;
use Airwallex\Main;
use Exception;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\ConnectionFinalize;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\ConnectionFinalizeResponse;

class ConnectionFlowController {
    const CACHE_KEY_PREFIX_CONNECTION_REQUEST_ID = 'awx_connection_request_id_';
    const CACHE_KEY_PREFIX_CONNECTION_FINALIZE = 'awx_connection_finalize_';
    const ROUTE_SLUG_CONNECTION_CALLBACK = 'airwallex_connection_callback';
    protected $cacheService = null;

    public function __construct() {
        $this->cacheService = CacheService::getInstance();
    }

    public function startConnection() {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wc_clean() recursively sanitizes the value, but the sniff doesn't recognize it.
        $env = isset($_POST['env']) ? wc_clean(wp_unslash($_POST['env'])) : 'prod';

        try {
            check_ajax_referer('wc-airwallex-admin-settings-start-connection-flow', 'security');

            if ( ! current_user_can( 'manage_woocommerce' ) ) {
                throw new Exception(__('You do not have permission to perform this action.', 'airwallex-online-payments-gateway'));
            }

            if ( ! is_string( $env ) || ! Util::isValidEnvironment( $env ) ) {
                throw new Exception(__('Invalid request.', 'airwallex-online-payments-gateway'));
            }

            LogService::getInstance()->debug('Start connection for ' . $env . ' environment');

            $requestId = Util::generateUuidV4();
            $this->cacheService->set(
                self::CACHE_KEY_PREFIX_CONNECTION_REQUEST_ID . $requestId,
                [
                    'requestId' => $requestId,
                    'env'       => $env,
                    // Bind the flow to the admin who started it so the callback
                    // cannot be replayed by, or redirected through, anyone else.
                    'userId'    => get_current_user_id(),
                ],
                MINUTE_IN_SECONDS * 30
            );
            $domainUrl = Util::getDomainUrl($env);
            $startConnectionParams = [
                'platform'  => 'woo',
                'origin'    => Util::getOriginFromUrl( home_url() ),
                'returnUrl' => WC()->api_request_url( self::ROUTE_SLUG_CONNECTION_CALLBACK ),
                'requestId' => $requestId,
            ];
            $startConnectionUrl = $domainUrl . '/payment_app/plugin/api/v1/connection/start/?' . http_build_query($startConnectionParams);

            LogService::getInstance()->debug('Connection url generated');

            wp_send_json([
                'success' => true,
                'redirect_url' => $startConnectionUrl,
            ]);
        } catch (Exception $e) {
            LogService::getInstance()->error('Failed to start connection', $e->getMessage());
            wp_send_json([
                'success' => false,
                'message' => __('Something went wrong while trying to connect your account. Please try again.', 'airwallex-online-payments-gateway'),
            ]);
        }
    }

    public function connectionCallback() {
        $code = $this->consumeCallbackCode();
        if ( function_exists( 'nocache_headers' ) ) {
            nocache_headers();
        }
        if ( ! headers_sent() ) {
            header( 'Referrer-Policy: no-referrer' );
        }

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_safe_redirect( home_url() );
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- OAuth-style callback reached via redirect from Airwallex; admin capability is verified above; wc_clean() sanitizes the value, but the sniff doesn't recognize it.
        $requestId = isset( $_GET['requestId'] ) ? wc_clean( wp_unslash( $_GET['requestId'] ) ) : '';
        $requestId = is_string( $requestId ) ? $requestId : '';

        LogService::getInstance()->debug(
            'Connection flow callback',
            [
                'requestId' => '' !== $requestId ? sanitize_text_field( $requestId ) : null,
            ]
        );

        // Validate the state token (requestId) before entering the try/catch block
        // that mutates connection settings on failure. An invalid, replayed, or
        // cross-user callback request must be rejected without altering store options.
        $cachedRequestData = '' !== $requestId
            ? $this->cacheService->get( self::CACHE_KEY_PREFIX_CONNECTION_REQUEST_ID . $requestId )
            : null;
        $cachedUserId  = is_array( $cachedRequestData ) && isset( $cachedRequestData['userId'] ) ? (int) $cachedRequestData['userId'] : 0;
        $currentUserId = get_current_user_id();
        if ( ! is_array( $cachedRequestData )
            || empty( $cachedRequestData['requestId'] )
            || ! hash_equals( (string) $cachedRequestData['requestId'], $requestId )
            || $cachedUserId <= 0
            || $cachedUserId !== $currentUserId
            || ! empty( $cachedRequestData['consumed'] ) ) {
            LogService::getInstance()->error( 'Failed to finalize connection', 'Invalid request state.' );
            wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=airwallex_general' ) );
            return;
        }

        try {
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Upstream Airwallex connection callback encodes the gzipped bearer token in base64.
            $decodedCode = is_string( $code ) && '' !== $code ? base64_decode( $code, true ) : false;
            unset( $code );
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Suppress gzdecode warnings so malformed payloads are not echoed into PHP error logs.
            $accessToken = ( is_string( $decodedCode ) && '' !== $decodedCode ) ? @gzdecode( $decodedCode, 65536 ) : false;
            unset( $decodedCode );
            if ( ! is_string( $accessToken ) || '' === $accessToken ) {
                throw new Exception( __( 'Invalid request.', 'airwallex-online-payments-gateway' ) );
            }
            $baseUrl = home_url();
            $validationToken = Util::generateUuidV4();
            $connectionTtl = MINUTE_IN_SECONDS * 5;
            $this->cacheService->set(self::CACHE_KEY_PREFIX_CONNECTION_FINALIZE . $requestId, $validationToken, $connectionTtl);
            // Keep the record alive for saveAccountSetting() (it reads env from
            // here), but mark it redeemed so the callback cannot be replayed.
            $cachedRequestData['consumed'] = true;
            $this->cacheService->set(self::CACHE_KEY_PREFIX_CONNECTION_REQUEST_ID . $requestId, $cachedRequestData, $connectionTtl);

            $finalizeRequest = (new ConnectionFinalize())
                ->setPlatform('woo')
                ->setOrigin(Util::getOriginFromUrl($baseUrl))
                ->setBaseUrl($baseUrl)
                ->setWebhookNotificationUrl(WC()->api_request_url( Main::ROUTE_SLUG_WEBHOOK ))
                ->setConnectionFinalizeToken($validationToken)
                ->setAccessToken($accessToken)
                ->setRequestId($requestId);
            unset( $accessToken );

            /** @var ConnectionFinalizeResponse $connectionFinalizeResponse */
            $connectionFinalizeResponse = $finalizeRequest->send();

            if (!empty($connectionFinalizeResponse->getError())) {
                LogService::getInstance()->error('connectionCallback', $connectionFinalizeResponse->getError());
                throw new Exception($connectionFinalizeResponse->getError());
            }
            wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=checkout&section=airwallex_general'));
        } catch (Exception $e) {
            $this->cacheService->remove( self::CACHE_KEY_PREFIX_CONNECTION_REQUEST_ID . $requestId );
            $this->cacheService->remove( self::CACHE_KEY_PREFIX_CONNECTION_FINALIZE . $requestId );

            // Connection flow failed after state verification. Switch the active mode
            // to API key so the settings screen shows the fallback API key inputs.
            $targetEnv = isset( $cachedRequestData['env'] ) && is_string( $cachedRequestData['env'] ) ? $cachedRequestData['env'] : null;
            if ( Util::isSandboxEnvironment( $targetEnv ) ) {
                update_option('airwallex_connection_type_demo', 'api_key');
            } else {
                update_option('airwallex_connection_type', 'api_key');
            }

            wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=checkout&section=airwallex_general&error=connection_failed'));
            LogService::getInstance()->error('Failed to finalize connection', $e->getMessage());
        }
	}

	public function saveAccountSetting() {
        $requestId = '';
        try {
            LogService::getInstance()->debug('Save Account Setting');

            $headers = Util::getRequestHeaders();
            $content = file_get_contents( 'php://input' );
            $postData = json_decode($content, true);
            if ( ! is_array( $postData ) ) {
                $postData = array();
            }
            $requestId = isset($postData['request_id']) ? wc_clean(wp_unslash($postData['request_id'])) : '';

            $cachedRequestData = $this->cacheService->get(self::CACHE_KEY_PREFIX_CONNECTION_REQUEST_ID . $requestId);
            if ( ! is_array( $cachedRequestData ) || empty( $cachedRequestData['env'] ) || ! is_string( $cachedRequestData['env'] ) ) {
                throw new Exception(__('Invalid request.', 'airwallex-online-payments-gateway'));
            }
            $cachedToken = $this->cacheService->get(self::CACHE_KEY_PREFIX_CONNECTION_FINALIZE . $requestId);
            $this->verifySignature($headers, $content, $cachedToken);

            // Capture whether the whole store had no credentials BEFORE we write
            // the flat options. One empty environment is not a fresh install.
            $wasNewClient = Util::isFreshStore();
            $optionSuffix = Util::isSandboxEnvironment( $cachedRequestData['env'] ) ? '_demo' : '';
            foreach (['client_id', 'api_key', 'webhook_secret', 'account_id', 'account_name'] as $key) {
                update_option( 'airwallex_' . $key . $optionSuffix, $this->accountSettingValue( $postData, $key ) );
            }
            update_option('airwallex_enable_sandbox', Util::isSandboxEnvironment( $cachedRequestData['env'] ) ? 'yes' : 'no');
            if ( Util::ENV_PROD === Util::normalizeEnvironment( $cachedRequestData['env'] ) ) {
                update_option('airwallex_connection_type', 'connection_flow');
            } else {
                update_option('airwallex_connection_type_demo', 'connection_flow');
            }

            // Keep the v2 account registry in sync with the OAuth connect
            // (RFC §5.3, §5.5.1): a fresh install's first connect seeds the
            // registry; when a registry already exists, the connect flow only
            // replaces the default account's credentials.
            $this->syncConnectedAccountRegistry( $cachedRequestData['env'], $postData, $wasNewClient );

            $this->cacheService->remove( self::CACHE_KEY_PREFIX_CONNECTION_REQUEST_ID . $requestId );
            $this->cacheService->remove( self::CACHE_KEY_PREFIX_CONNECTION_FINALIZE . $requestId );

            LogService::getInstance()->debug('Save Account Setting successfully');
            wp_send_json([
                'success' => true,
                'message' => __('Settings saved.', 'airwallex-online-payments-gateway'),
            ]);
        } catch (Exception $e) {
            LogService::getInstance()->error(
                'Failed to save settings',
                array(
                    'reason'         => $e->getMessage(),
                    'correlation_id' => Util::correlationId( $requestId ),
                )
            );
            wp_send_json([
                'success' => false,
                'message' => __('Failed to save settings.', 'airwallex-online-payments-gateway'),
            ]);
        }
	}

    private function syncConnectedAccountRegistry( $env, array $postData, $wasNewClient = false ) {
        $account = new ConnectedAccount(
            array(
                'account_id'      => $this->trimmedPostValue( $postData, 'account_id' ),
                'account_name'    => $this->trimmedPostValue( $postData, 'account_name' ),
                'client_id'       => $this->trimmedPostValue( $postData, 'client_id' ),
                'api_key'         => $this->trimmedPostValue( $postData, 'api_key' ),
                'webhook_secret'  => $this->trimmedPostValue( $postData, 'webhook_secret' ),
                'connection_type' => ConnectedAccount::CONNECTION_TYPE_FLOW,
            )
        );

        $repository = new AccountRepository();
        if ( $repository->registryExists() ) {
            $repository->updateDefaultAccount( $account, $env );
            return;
        }

        // No registry: only seed one for a genuinely fresh install (this connect
        // is the first credential the store ever had). An existing 1:1 merchant
        // who reconnects stays on v1 flat options and never opts in here.
        if ( $wasNewClient ) {
            $repository->initializeFromFirstConnect( $account, $env );
        }
    }

    private function trimmedPostValue( array $postData, $key ) {
        return isset( $postData[ $key ] ) ? trim( (string) $postData[ $key ] ) : '';
    }

    /**
     * Read the one-time connection code from the query string and immediately
     * scrub it from PHP superglobals so downstream hooks, redirect filters, or
     * error/audit loggers cannot record the raw token payload.
     *
     * @return string
     */
    private function consumeCallbackCode() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- OAuth-style callback reached via redirect from Airwallex; wc_clean() sanitizes the value.
        $code = isset( $_GET['code'] ) && is_string( $_GET['code'] ) ? wc_clean( wp_unslash( $_GET['code'] ) ) : '';
        unset( $_GET['code'], $_REQUEST['code'] );
        foreach ( array( 'QUERY_STRING', 'REQUEST_URI' ) as $serverKey ) {
            if ( isset( $_SERVER[ $serverKey ] ) && is_string( $_SERVER[ $serverKey ] ) ) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- In-place redaction of the query parameter in $_SERVER.
                $_SERVER[ $serverKey ] = preg_replace( '/(^|[?&])code=[^&#]*/', '$1code=[REDACTED]', $_SERVER[ $serverKey ] );
            }
        }
        return is_string( $code ) ? $code : '';
    }

    private function verifySignature( $headers, $msg, $secret ) {
        if ( ! is_string( $secret ) || '' === $secret ) {
            throw new Exception( 'Connection signature secret is not configured; refusing to process the request.' );
        }

        Util::verifySignature( $headers, $msg, $secret );
    }

    /**
     * @param array  $postData
     * @param string $key
     * @return string
     * @throws Exception
     */
    private function accountSettingValue( $postData, $key ) {
        if ( ! isset( $postData[ $key ] ) || ! is_string( $postData[ $key ] ) ) {
            throw new Exception( esc_html__( 'Invalid request. Missing required fields.', 'airwallex-online-payments-gateway' ) );
        }

        $value = trim( $postData[ $key ] );
        if ( '' === $value ) {
            throw new Exception( esc_html__( 'Invalid request. Missing required fields.', 'airwallex-online-payments-gateway' ) );
        }

        if ( strlen( $value ) > 2048 ) {
            throw new Exception( esc_html__( 'Invalid request.', 'airwallex-online-payments-gateway' ) );
        }

        return $value;
    }
}
