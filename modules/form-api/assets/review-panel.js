/**
 * "Check before publishing" for forms made or changed through the Form API (AI assistant).
 *
 * Data: window.jfbFormApiReview, built by JFB_Modules\Form_Api\Review\Review::for_form().
 * - Pre-publish panel: the checklist; Publish stays locked until the person ticks the confirmation.
 * - Document sidebar panel: the same checklist and the change history, any time.
 * - A notice when the editor opens a form that still needs the check.
 * Plain wp.* globals, no build step.
 */
( function ( wp, data ) {
	if ( ! wp || ! data || ! wp.plugins || ! wp.element ) {
		return;
	}

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var CheckboxControl = wp.components.CheckboxControl;
	var editorPkg = wp.editor || {};
	var editPostPkg = wp.editPost || {};
	var PrePublishPanel = editorPkg.PluginPrePublishPanel || editPostPkg.PluginPrePublishPanel;
	var DocumentPanel = editorPkg.PluginDocumentSettingPanel || editPostPkg.PluginDocumentSettingPanel;
	var LOCK = 'jfb-form-api-review';
	var DOMAIN = 'jet-form-builder';

	var colors = {
		danger: '#b32d2e',
		check: '#996800',
		info: '#50575e'
	};
	var levelText = {
		danger: __( 'Check carefully', DOMAIN ),
		check: __( 'Check', DOMAIN ),
		info: __( 'For information', DOMAIN )
	};

	function Item( props ) {
		var item = props.item;
		return el(
			'li',
			{ style: { margin: '0 0 12px', paddingLeft: '10px', borderLeft: '3px solid ' + ( colors[ item.level ] || colors.info ) } },
			el( 'div', { style: { fontSize: '11px', textTransform: 'uppercase', color: colors[ item.level ] || colors.info } }, levelText[ item.level ] || '' ),
			el( 'strong', null, item.title ),
			item.lines && item.lines.length
				? el(
					'ul',
					{ style: { margin: '4px 0 0 16px', listStyle: 'disc' } },
					item.lines.map( function ( line, index ) {
						return el( 'li', { key: index, style: { margin: '2px 0', wordBreak: 'break-word' } }, line );
					} )
				)
				: null
		);
	}

	function Checklist() {
		var items = data.items || [];
		if ( ! items.length ) {
			return el( 'p', null, __( 'The form has no actions, preset or risky fields. Still preview the form before publishing.', DOMAIN ) );
		}
		return el(
			'ul',
			{ style: { margin: 0, listStyle: 'none' } },
			items.map( function ( item, index ) {
				return el( Item, { key: index, item: item } );
			} )
		);
	}

	function Intro() {
		return el(
			'p',
			null,
			data.changed_gmt
				? sprintf(
					/* translators: 1: date and time (UTC), 2: user name. */
					__( 'This form was created or changed by the AI assistant (last change %1$s UTC, on behalf of %2$s). Check every item below and preview the form before publishing, so nothing on the site happens that you did not expect.', DOMAIN ),
					data.changed_gmt,
					data.user || ''
				)
				: __( 'This form was created or changed by the AI assistant. Check every item below and preview the form before publishing.', DOMAIN )
		);
	}

	function History() {
		var history = data.history || [];
		if ( ! history.length ) {
			return null;
		}
		return el(
			'details',
			{ style: { marginTop: '8px' } },
			el( 'summary', null, __( 'What the assistant changed', DOMAIN ) ),
			history.map( function ( entry, index ) {
				return el(
					'div',
					{ key: index, style: { margin: '8px 0' } },
					el( 'div', { style: { color: colors.info } }, entry.at + ' UTC · ' + ( entry.user || '' ) + ( entry.target ? ' · ' + entry.target : '' ) ),
					el(
						'ul',
						{ style: { margin: '2px 0 0 16px', listStyle: 'disc' } },
						( entry.changes || [] ).map( function ( change, changeIndex ) {
							return el( 'li', { key: changeIndex }, change );
						} )
					)
				);
			} )
		);
	}

	// Mounted only inside the pre-publish panel, so the lock never blocks "Save draft".
	function Confirm() {
		var checkedState = useState( false );
		var checked = checkedState[ 0 ];
		var setChecked = checkedState[ 1 ];
		var dispatch = wp.data.dispatch( 'core/editor' );

		useEffect(
			function () {
				if ( checked ) {
					dispatch.unlockPostSaving( LOCK );
				} else {
					dispatch.lockPostSaving( LOCK );
				}
				return function () {
					dispatch.unlockPostSaving( LOCK );
				};
			},
			[ checked ]
		);

		return el(
			Fragment,
			null,
			el( CheckboxControl, {
				label: __( 'I have checked these items and previewed the form', DOMAIN ),
				checked: checked,
				onChange: setChecked
			} ),
			checked ? null : el( 'p', { style: { color: colors.danger } }, __( 'Publish is locked until you confirm the check.', DOMAIN ) )
		);
	}

	function PrePublish() {
		return el(
			PrePublishPanel,
			{ title: __( 'Check before publishing: made with the AI assistant', DOMAIN ), initialOpen: true },
			el( Intro ),
			el( Checklist ),
			el( Confirm )
		);
	}

	function Sidebar() {
		return el(
			DocumentPanel,
			{ name: 'jfb-form-api-review', title: __( 'AI assistant: check before publishing', DOMAIN ), className: 'jfb-form-api-review' },
			data.reviewed
				? el(
					'p',
					null,
					sprintf(
						/* translators: 1: user name, 2: date and time (UTC). */
						__( 'Checked and published by %1$s on %2$s UTC.', DOMAIN ),
						data.reviewed.user || '',
						data.reviewed.at || ''
					)
				)
				: el( Intro ),
			el( Checklist ),
			el( History )
		);
	}

	function Plugin() {
		useEffect( function () {
			var status = wp.data.select( 'core/editor' ).getEditedPostAttribute( 'status' );
			if ( data.needs_review && 'publish' !== status ) {
				wp.data.dispatch( 'core/notices' ).createWarningNotice(
					__( 'This form was made with the AI assistant. Before publishing, check the list in the publish panel or in the "AI assistant" section of the sidebar.', DOMAIN ),
					{ id: 'jfb-form-api-review', isDismissible: true }
				);
			}
		}, [] );

		var needsPrePublish = data.needs_review && PrePublishPanel;

		return el(
			Fragment,
			null,
			needsPrePublish ? el( PrePublish ) : null,
			DocumentPanel ? el( Sidebar ) : null
		);
	}

	wp.plugins.registerPlugin( 'jfb-form-api-review', { render: Plugin, icon: null } );
}( window.wp, window.jfbFormApiReview ) );
