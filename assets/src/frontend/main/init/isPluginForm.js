/**
 * The scripts run settings from the markup of a form as code (formulas,
 * conditions), so they may start only on a form printed by the plugin.
 * Post content can hold a <form> of another block with the class and the
 * wrapper of the plugin, and with any data-* attributes inside.
 *
 * The server prints data-form-id on the <form> tag itself, and the author of
 * a post cannot add it there. Elements inside the form prove nothing: hidden
 * fields and even a whole real form can be placed in a foreign one.
 *
 * Controls of a form shadow its own properties (a field named "dataset"),
 * so the native method is used.
 */
const { getAttribute } = window.Element.prototype;

/**
 * @param {HTMLFormElement} form
 * @return {boolean}
 */
function isPluginForm( form ) {
	return Boolean( getAttribute.call( form, 'data-form-id' ) );
}

export default isPluginForm;
