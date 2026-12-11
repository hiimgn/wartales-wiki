import { dispatch as wpDispatch } from "@wordpress/data";

/**
 * Switch the editor's preview device ("Desktop", "Tablet", "Mobile").
 *
 * WordPress 6.5 moved it to `dispatch( 'core/editor' ).setDeviceType()`; the
 * `__experimentalSetPreviewDeviceType` action of `core/edit-post` and
 * `core/edit-site` logs a deprecation warning on every call and goes away in
 * a later release (#254). Older WordPress (the plugin supports 6.4) still
 * only has the experimental one, so fall back to it.
 *
 * @param {string}   deviceType  "Desktop", "Tablet" or "Mobile".
 * @param {string}   editorStore Legacy store to fall back to: core/edit-post or core/edit-site.
 * @param {Function} dispatch    The data `dispatch` to use; callers that receive one pass it in.
 */
const setPreviewDeviceType = (deviceType, editorStore = "core/edit-post", dispatch = wpDispatch) => {
	const editor = dispatch("core/editor");
	if (editor && typeof editor.setDeviceType === "function") {
		editor.setDeviceType(deviceType);
		return;
	}

	const legacy = dispatch(editorStore);
	if (legacy && typeof legacy.__experimentalSetPreviewDeviceType === "function") {
		legacy.__experimentalSetPreviewDeviceType(deviceType);
	}
};

export default setPreviewDeviceType;
