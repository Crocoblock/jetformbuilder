import cleanForeignElements from './cleanForeignElements';
import isPluginForm from './isPluginForm';

/**
 * Has to be called before any script reads the form, wherever an Observable
 * is created for it: the settings in its markup are run as code.
 *
 * @param {HTMLFormElement} form
 * @return {boolean} False when the form must not be started.
 */
function prepareForm( form ) {
	if ( !isPluginForm( form ) ) {
		return false;
	}

	cleanForeignElements( form );

	return true;
}

export default prepareForm;
