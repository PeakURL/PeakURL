import type { RoleDefinition } from "@/api";

/** Resolve the visible switches and the exact permission changes that can be saved. */
export function getRoleDraft(
	role: RoleDefinition,
	edits: Record<string, boolean> = {}
) {
	const values: Record<string, boolean> = {};
	const changes: Record<string, boolean> = {};

	for (const cap of role.capabilities) {
		values[cap.id] =
			cap.applicable &&
			(cap.protected ? cap.enabled : (edits[cap.id] ?? cap.enabled));
	}
	for (const cap of role.capabilities) {
		const enabled =
			values[cap.id] === true &&
			(!cap.requires || values[cap.requires] === true);
		values[cap.id] = enabled;
		if (cap.applicable && !cap.protected && enabled !== cap.enabled) {
			changes[cap.id] = enabled;
		}
	}
	return { values, changes, isDirty: Object.keys(changes).length > 0 };
}
