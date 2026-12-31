// styles
import './main.pcss'

import initElementor from './init/initElementor';
import BaseSignal from './signals/BaseSignal';
import ReactiveVar from './reactive/ReactiveVar';
import ReactiveHook from './reactive/ReactiveHook';
import ReactiveSet from './reactive/ReactiveSet';
import LoadingReactiveVar from './reactive/LoadingReactiveVar';
import InputData from './inputs/InputData';
import Observable from './Observable';
import ReportingInterface from './reporting/ReportingInterface';
import {
	allRejected,
	getLanguage,
	toHTML,
	isEmpty,
	getOffsetTop,
	focusOnInvalidInput,
	isVisible, getScrollParent, applyUserAgents, isUA, resetInputHtmlAttrsRegistry,
} from './functions';
import Restriction from './reporting/restrictions/Restriction';
import RestrictionError from './reporting/RestrictionError';
import {
	validateInputs,
	validateInputsAll,
	getValidateCallbacks,
	resetReportingRegistry,
} from './reporting/functions';

import './calc.module/main';
import {
	getParsedName,
	populateInputs,
	resetInputRegistry,
} from './inputs/functions';
import initForm from './init/initForm';
import prepareForm from './init/prepareForm';
import BaseHtmlAttr from './attrs/BaseHtmlAttr';
import queryByAttrValue from './html.macro/queryByAttrValue';
import iterateComments from './html.macro/iterateComments';
import iterateJfbComments from './html.macro/iterateJfbComments';
import observeComment from './html.macro/observeComment';
import observeMacroAttr from './html.macro/observeMacroAttr';
import RequiredRestriction from './reporting/restrictions/RequiredRestriction';
import { resetSignalRegistry } from './signals/functions';
import { setPostContext, refreshPostContext } from './submit/postContext';

function resetRuntimeRegistries() {
	resetInputHtmlAttrsRegistry();
	resetInputRegistry();
	resetSignalRegistry();
	resetReportingRegistry();
}

window.JetFormBuilderAbstract = {
	...(
		window.JetFormBuilderAbstract ?? {}
	),
	InputData,
	BaseSignal,
	ReactiveVar,
	ReactiveHook,
	LoadingReactiveVar,
	Observable,
	ReportingInterface,
	Restriction,
	RestrictionError,
	BaseHtmlAttr,
	ReactiveSet,
	RequiredRestriction,
};

window.JetFormBuilderFunctions = {
	...(
		window.JetFormBuilderFunctions ?? {}
	),
	allRejected,
	getLanguage,
	toHTML,
	validateInputs,
	validateInputsAll,
	getParsedName,
	isEmpty,
	getValidateCallbacks,
	getOffsetTop,
	focusOnInvalidInput,
	populateInputs,
	isVisible,
	queryByAttrValue,
	iterateComments,
	observeMacroAttr,
	observeComment,
	iterateJfbComments,
	getScrollParent,
	isUA,
	resetRuntimeRegistries,
	setPostContext,
	refreshPostContext,
	prepareForm,
};

document.addEventListener( 'DOMContentLoaded', applyUserAgents );

jQuery( () => JetPlugins.init() );

JetPlugins.bulkBlocksInit( [
	{
		block: 'jet-forms.form-block',
		callback: initForm,
		condition: () => 'loading' !== document.readyState,
	},
] );

jQuery( window ).on( 'elementor/frontend/init', initElementor );

addEventListener( 'load', () => {
	/**
	 * @type {Observable[]}
	 */
	const forms = Object.values( window.JetFormBuilder );

	for ( const root of forms ) {
		if ( !( root instanceof Observable ) ) {
			continue;
		}
		root.reQueryValues();
	}
} );
