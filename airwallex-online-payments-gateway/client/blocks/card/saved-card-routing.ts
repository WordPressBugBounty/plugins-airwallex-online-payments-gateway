export interface SavedCardRouting {
	enabled?: boolean;
	basis?: string;
	has_rules?: boolean;
	enabled_account_count?: number;
}

export function savedCardsCheckoutField(routing: SavedCardRouting | undefined): 'billing_country' | 'shipping_country' | null {
	if (!routing?.enabled || !routing.has_rules) {
		return null;
	}
	if (typeof routing.enabled_account_count === 'number' && routing.enabled_account_count <= 1) {
		return null;
	}
	if (routing.basis === 'billing_country' || routing.basis === 'shipping_country') {
		return routing.basis;
	}
	return null;
}
