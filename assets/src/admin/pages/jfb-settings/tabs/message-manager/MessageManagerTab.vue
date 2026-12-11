<template>
	<div>
		<div class="jfb-message-manager-hint">
			{{ __( 'Fields show the built-in text by default, edit it to change the message for all forms. Clear a field to return to the built-in text. Messages set in a form take priority over these ones. Click Save to apply the changes.', 'jet-form-builder' ) }}
		</div>
		<cx-vui-component-wrapper
			v-for="( type ) in messageTypes"
			:key="type"
			:label="storage[ type ].label"
			:wrapper-css="[ 'equalwidth' ]"
		>
			<input
				type="text"
				class="jfb-message-manager-input"
				:placeholder="storage[ type ].default"
				:value="storage[ type ].value"
				@input="changeVal( type, $event.target.value )"
			/>
		</cx-vui-component-wrapper>
	</div>
</template>

<script>

const { i18n } = window.JetFBMixins;

export default {
	name: 'message-manager-tab',
	props: {
		incoming: {
			type: Object,
			default: () => ( {} ),
		},
	},
	mixins: [ i18n ],
	data() {
		return {
			storage: this.prepareStorage( this.incoming ),
		};
	},
	computed: {
		messageTypes() {
			return Object.keys( this.storage );
		},
	},
	methods: {
		/**
		 * A field without a site-wide text starts with the built-in one,
		 * so it is easier to adjust. The server stores a text equal to the
		 * built-in one as "not set", so unchanged fields stay inherited.
		 */
		prepareStorage( incoming ) {
			const storage = JSON.parse( JSON.stringify( incoming ) );

			Object.keys( storage ).forEach( ( type ) => {
				if ( ! storage[ type ].value ) {
					storage[ type ].value = storage[ type ].default || '';
				}
			} );

			return storage;
		},
		getSavableData() {
			const data = {};

			this.messageTypes.forEach( ( type ) => {
				data[ type ] = this.storage[ type ].value;
			} );

			return data;
		},
		getRequestOnSave() {
			return {
				data: this.getSavableData(),
			};
		},
		changeVal( type, value ) {
			this.$set( this.storage[ type ], 'value', value );
		},
	},
};

</script>

<style scoped>
.jfb-message-manager-input {
	width: 100%;
	margin-bottom: 8px;
}

/* the same look and offsets as the description and the rows of cx-vui components */
.jfb-message-manager-hint {
	padding: 20px;
	font-size: 13px;
	line-height: 1.5;
	color: #7b7e81;
	border-bottom: 1px solid #ececec;
}
</style>
