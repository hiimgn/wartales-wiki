import { select as wpSelect } from "@wordpress/data";

/**
 * The editor's current preview device type ("Desktop", "Tablet", "Mobile").
 *
 * WordPress 6.5 moved it to `select( 'core/editor' ).getDeviceType()`; the
 * `__experimentalGetPreviewDeviceType` selector of `core/edit-post` and
 * `core/edit-site` logs a deprecation warning on every call and goes away in
 * a later release (#254). Older WordPress (the plugin supports 6.4) still
 * only has the experimental one, so fall back to it.
 *
 * @param {string}   editorStore Legacy store to fall back to: core/edit-post or core/edit-site.
 * @param {Function} select      The data `select` to use; callers that receive one pass it in.
 * @return {string} The device type, "Desktop" when neither is available.
 */
const getPreviewDeviceType = (editorStore = "core/edit-post", select = wpSelect) => {
	const editor = select("core/editor");
	if (editor && typeof editor.getDeviceType === "function") {
		return editor.getDeviceType();
	}

	const legacy = select(editorStore);
	if (legacy && typeof legacy.__experimentalGetPreviewDeviceType === "function") {
		return legacy.__experimentalGetPreviewDeviceType();
	}

	return "Desktop";
};

export default getPreviewDeviceType;
