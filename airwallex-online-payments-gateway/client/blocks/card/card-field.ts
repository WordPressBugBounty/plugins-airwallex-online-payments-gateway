export interface CardFieldDetail {
	// The card docs name this `completed`. The checkout elements bundle
	// copies the same flag onto the DOM event as `complete`.
	completed?: boolean;
	complete?: boolean;
	empty?: boolean;
	error?: { message?: string; code?: string } | null;
}

export interface CardFieldState {
	completed: boolean;
	errorMessage: string;
}

export const readCompletedFlag = (
	detail: { completed?: boolean; complete?: boolean } | null | undefined,
	previous: boolean,
): boolean => {
	if (!detail || (typeof detail.completed !== 'boolean' && typeof detail.complete !== 'boolean')) {
		return previous;
	}
	return Boolean(detail.completed ?? detail.complete);
};

export const readCardFieldDetail = (
	detail: CardFieldDetail | undefined | null,
	previous?: CardFieldState,
): CardFieldState | null => {
	const hasCompleted = typeof detail?.completed === 'boolean' || typeof detail?.complete === 'boolean';
	const hasEmpty = typeof detail?.empty === 'boolean';
	const hasError = Boolean(detail && typeof detail === 'object' && 'error' in detail);
	if (!hasCompleted && !hasEmpty && !hasError) {
		return null;
	}
	const rawError = detail!.empty || detail!.error?.code === 'required'
		? ''
		: (detail!.error?.message || '');
	const completed = hasCompleted
		? Boolean(detail!.completed ?? detail!.complete)
		: (!rawError && Boolean(previous?.completed));
	return {
		completed,
		errorMessage: completed ? '' : rawError,
	};
};

export const fieldErrorMessage = (
	field: CardFieldState,
	incompleteMessage: string,
	includeRequired: boolean,
): string => {
	if (field.completed) {
		return '';
	}
	return includeRequired ? (field.errorMessage || incompleteMessage) : field.errorMessage;
};
