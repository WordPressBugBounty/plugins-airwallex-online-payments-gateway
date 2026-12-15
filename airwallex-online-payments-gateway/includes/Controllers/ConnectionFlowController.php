<?php
namespace Airwallex\Controllers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Airwallex\Account\AccountRepository;
use Airwallex\Account\ConnectedAccount;
use Airwallex\Services\LogService;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\Log as RemoteLog;
use Airwallex\Services\CacheService;
use Airwallex\Services\Util;
use Airwallex\Services\WebhookProvisioningService;
use Airwallex\Main;
use Exception;
use Airwallex\PayappsPlugin\CommonLibrary\Configuration\Init as CommonLibraryInit;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\ConnectionFinalize;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\ConnectionFinalizeResponse;

class ConnectionFlowController {
    const CACHE_KEY_PREFIX_CONNECTION_REQUEST_ID = 'awx_connection_request_id_';
    const CACHE_KEY_PREFIX_CONNECTION_FINALIZE = 'awx_connection_finalize_';
    const ROUTE_SLUG_CONNECTION_CALLBACK = 'airwallex_connection_callback';
    protected ?CacheService $cacheService = null;

    public function __construct() {
        $this->cacheService = CacheService::getInstance();
    }

    public function startConnection() {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wc_clean() recursively sanitizes the value, but the sniff doesn't recognize it.
        $env = isset($_POST['env']) && is_string($_POST['env']) ? wc_clean(wp_unslash($_POST['env'])) : 'prod';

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
            LogService::getInstance()->error(
                'Failed to start connection flow.',
                LogService::exceptionMetadata( $e ),
                '',
                RemoteLog::ON_CONNECTION_ERROR
            );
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
        $requestId = isset( $_GET['requestId'] ) && is_string( $_GET['requestId'] ) ? wc_clean( wp_unslash( $_GET['requestId'] ) ) : '';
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
        $cachedEnv     = is_array( $cachedRequestData ) && isset( $cachedRequestData['env'] ) && is_string( $cachedRequestData['env'] ) ? $cachedRequestData['env'] : '';
        $currentUserId = get_current_user_id();
        if ( ! is_array( $cachedRequestData )
            || empty( $cachedRequestData['requestId'] )
            || ! hash_equals( (string) $cachedRequestData['requestId'], $requestId )
            || $cachedUserId <= 0
            || $cachedUserId !== $currentUserId
            || ! Util::isValidEnvironment( $cachedEnv )
            || ! empty( $cachedRequestData['consumed'] ) ) {
            LogService::getInstance()->error(
                'Failed to finalize connection due to invalid request state.',
                array( 'error_code' => RemoteLog::ERROR_CODE_AUTH_FAILED ),
                '',
                RemoteLog::ON_CONNECTION_ERROR
            );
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

            $targetEnv = Util::normalizeApiEnvironment( $cachedEnv );

            /** @var ConnectionFinalizeResponse $connectionFinalizeResponse */
            $connectionFinalizeResponse = Util::withPreservedInit(
                function () use ( $finalizeRequest, $targetEnv ) {
                    CommonLibraryInit::getInstance()->updateConfig(
                        array(
                            'env' => $targetEnv,
                        )
                    );
                    return $finalizeRequest->send();
                }
            );

            if (!empty($connectionFinalizeResponse->getError())) {
                throw new Exception($connectionFinalizeResponse->getError());
            }
            wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=checkout&section=airwallex_general'));
        } catch (Exception $e) {
            $this->cacheService->remove( self::CACHE_KEY_PREFIX_CONNECTION_REQUEST_ID . $requestId );
            $this->cacheService->remove( self::CACHE_KEY_PREFIX_CONNECTION_FINALIZE . $requestId );

            // Connection flow failed after state verification. Switch the active mode
            // to API key so the settings screen shows the fallback API key inputs.
            if ( Util::isSandboxEnvironment( $cachedEnv ) ) {
                update_option('airwallex_connection_type_demo', 'api_key');
            } else {
                update_option('airwallex_connection_type', 'api_key');
            }

            wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=checkout&section=airwallex_general&error=connection_failed'));
            LogService::getInstance()->error(
                'Failed to finalize connection flow.',
                LogService::exceptionMetadata( $e ),
                '',
                RemoteLog::ON_CONNECTION_ERROR
            );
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
            $requestId = isset($postData['request_id']) && is_string($postData['request_id']) ? wc_clean(wp_unslash($postData['request_id'])) : '';
            $requestId = is_string($requestId) ? $requestId : '';

            $cachedRequestData = $this->cacheService->get(self::CACHE_KEY_PREFIX_CONNECTION_REQUEST_ID . $requestId);
            if ( ! is_array( $cachedRequestData ) || empty( $cachedRequestData['env'] ) || ! is_string( $cachedRequestData['env'] ) ) {
                throw new Exception(__('Invalid request.', 'airwallex-online-payments-gateway'));
            }
            $cachedToken = $this->cacheService->get(self::CACHE_KEY_PREFIX_CONNECTION_FINALIZE . $requestId);
            $this->verifySignature($headers, $content, $cachedToken);

            // Validate all incoming fields before reading or writing store options.
            $env    = $cachedRequestData['env'];
            $values = array();
            foreach ( array( 'client_id', 'api_key', 'webhook_secret', 'account_id', 'account_name' ) as $key ) {
                $values[ $key ] = $this->accountSettingValue( $postData, $key );
            }

            // Consume one-time callback tokens immediately so concurrent replays cannot pass verification during remote cleanup.
            $this->cacheService->remove( self::CACHE_KEY_PREFIX_CONNECTION_REQUEST_ID . $requestId );
            $this->cacheService->remove( self::CACHE_KEY_PREFIX_CONNECTION_FINALIZE . $requestId );

            $wasNewClient    = Util::isFreshStore();
            $repository      = new AccountRepository();
            $hadRegistry     = $repository->registryExists();
            $previousAccount = $hadRegistry
                ? $repository->getDefault( $env )
                : ConnectedAccount::fromLegacyOptions( $env );
            $newAccount      = new ConnectedAccount(
                array(
                    'account_id'      => $values['account_id'],
                    'account_name'    => $values['account_name'],
                    'client_id'       => $values['client_id'],
                    'api_key'         => $values['api_key'],
                    'webhook_secret'  => $values['webhook_secret'],
                    'connection_type' => ConnectedAccount::CONNECTION_TYPE_FLOW,
                )
            );
            // Persist the registry before writing flat options or cleaning up remote webhooks so a write failure fails closed.
            if ( ! $this->syncConnectedAccountRegistry( $env, $newAccount, $wasNewClient ) ) {
                throw new Exception( __( 'Failed to save settings.', 'airwallex-online-payments-gateway' ) );
            }
            $optionSuffix = Util::isSandboxEnvironment( $env ) ? '_demo' : '';
            foreach ( $values as $key => $value ) {
                update_option( 'airwallex_' . $key . $optionSuffix, $value );
            }
            update_option( 'airwallex_enable_sandbox', Util::isSandboxEnvironment( $env ) ? 'yes' : 'no' );
            if ( Util::ENV_PROD === Util::normalizeEnvironment( $env ) ) {
                update_option('airwallex_connection_type', 'connection_flow');
            } else {
                update_option('airwallex_connection_type_demo', 'connection_flow');
            }
            $this->cleanupReplacedWebhook( $env, $previousAccount, $newAccount );
            WebhookProvisioningService::clearStatusCache( $newAccount, $env );
            if ( $previousAccount instanceof ConnectedAccount && $previousAccount->hasCredentials() ) {
                WebhookProvisioningService::clearStatusCache( $previousAccount, $env );
            }

            LogService::getInstance()->debug('Save Account Setting successfully');
            wp_send_json([
                'success' => true,
                'message' => __('Settings saved.', 'airwallex-online-payments-gateway'),
            ]);
        } catch (Exception $e) {
            LogService::getInstance()->error(
                'Failed to save account settings.',
                LogService::exceptionMetadata(
                    $e,
                    array( 'correlation_id' => Util::correlationId( $requestId ) )
                ),
                '',
                RemoteLog::ON_CONNECTION_ERROR
            );
            wp_send_json([
                'success' => false,
                'message' => __('Failed to save settings.', 'airwallex-online-payments-gateway'),
            ]);
        }
    }

    private function syncConnectedAccountRegistry( $env, ConnectedAccount $account, $wasNewClient = false ): bool {
        return ( new AccountRepository() )->syncConnectedDefault( $account, $env, (bool) $wasNewClient );
    }

    /**
     * Best-effort cleanup of an API-key-provisioned webhook replaced by OAuth.
     *
     * @param string                $env
     * @param ConnectedAccount|null $previousAccount
     * @param ConnectedAccount      $newAccount
     */
    private function cleanupReplacedWebhook(
        string $env,
        ?ConnectedAccount $previousAccount,
        ConnectedAccount $newAccount
    ): void {
        $sameAccount = $previousAccount instanceof ConnectedAccount && $previousAccount->getAccountId() === $newAccount->getAccountId();
        if ( $sameAccount ) {
            $option = WebhookProvisioningService::optionKey( $env, $newAccount->getAccountId() );
            if ( $previousAccount->hasCredentials()
                && ! empty( get_option( $option, array() ) )
                && ! hash_equals( $previousAccount->getWebhookSecret(), $newAccount->getWebhookSecret() ) ) {
                ( new WebhookProvisioningService() )->remove( $previousAccount, $env );
            } else {
                delete_option( $option );
            }
            return;
        }

        if ( $previousAccount instanceof ConnectedAccount ) {
            WebhookProvisioningService::cleanupReplacedAccount( new AccountRepository(), $previousAccount, $env );
        }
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
