<?php

namespace Airwallex\Account;

use Airwallex\Services\Util;

class ConnectedAccount {

	const ORDER_META_ACCOUNT_ID = '_airwallex_account_id';

	const TOKEN_META_ACCOUNT_ID = 'awx_account_id';

	const CONNECTION_TYPE_FLOW    = 'connection_flow';
	const CONNECTION_TYPE_API_KEY = 'api_key';

	private string $accountId;

	private string $accountName;

	private string $clientId;

	private string $apiKey;

	private string $webhookSecret;

	private string $connectionType;

	private bool $enabled;

	private bool $migratedFromV1;

	public function __construct( array $data ) {
		$this->accountId      = isset( $data['account_id'] ) ? (string) $data['account_id'] : '';
		$this->accountName    = isset( $data['account_name'] ) ? (string) $data['account_name'] : '';
		$this->clientId       = isset( $data['client_id'] ) ? (string) $data['client_id'] : '';
		$this->apiKey         = isset( $data['api_key'] ) ? (string) $data['api_key'] : '';
		$this->webhookSecret  = isset( $data['webhook_secret'] ) ? (string) $data['webhook_secret'] : '';
		$this->connectionType = isset( $data['connection_type'] ) ? (string) $data['connection_type'] : self::CONNECTION_TYPE_API_KEY;
		$this->enabled        = isset( $data['enabled'] ) ? (bool) $data['enabled'] : true;
		$this->migratedFromV1 = isset( $data['migrated_from_v1'] ) ? (bool) $data['migrated_from_v1'] : false;
	}

	public static function fromLegacyOptions( string $env = '' ): self {
		$connectionType = self::CONNECTION_TYPE_API_KEY;
		if ( Util::isConnectedViaConnectionFlow( $env ) ) {
			$connectionType = self::CONNECTION_TYPE_FLOW;
		}

		return new self(
			array(
				'account_id'       => Util::getLegacyAccountId( $env ),
				'account_name'     => Util::getLegacyAccountName( $env ),
				'client_id'        => Util::getLegacyClientId( $env ),
				'api_key'          => Util::getLegacyApiKey( $env ),
				'webhook_secret'   => Util::getLegacyWebhookSecret( $env ),
				'connection_type'  => $connectionType,
				'enabled'          => true,
				'migrated_from_v1' => false,
			)
		);
	}

	public function getAccountId(): string {
		return $this->accountId;
	}

	public function getAccountName(): string {
		return $this->accountName;
	}

	public function getClientId(): string {
		return $this->clientId;
	}

	public function getApiKey(): string {
		return $this->apiKey;
	}

	public function getWebhookSecret(): string {
		return $this->webhookSecret;
	}

	public function getConnectionType(): string {
		return $this->connectionType;
	}

	public function isEnabled(): bool {
		return $this->enabled;
	}

	public function isMigratedFromV1(): bool {
		return $this->migratedFromV1;
	}

	public function hasCredentials(): bool {
		return '' !== $this->clientId && '' !== $this->apiKey;
	}

	public function toArray(): array {
		return array(
			'account_name'     => $this->accountName,
			'client_id'        => $this->clientId,
			'api_key'          => $this->apiKey,
			'webhook_secret'   => $this->webhookSecret,
			'connection_type'  => $this->connectionType,
			'enabled'          => $this->enabled,
			'migrated_from_v1' => $this->migratedFromV1,
		);
	}
}
