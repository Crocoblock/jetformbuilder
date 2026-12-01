<?php

namespace JFB_Modules\Form_Api\Profiles;

use JFB_Modules\Form_Api\Serialization\Static_Markup;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Single source of truth for what can be authored through the Form API.
 *
 * Anything without a profile is still read and preserved, but treated as opaque.
 * Extensions register their profiles on `jet-form-builder/form-api/register-profiles`.
 */
final class Registry {

	/**
	 * @var Block_Profile[]
	 */
	private $blocks = array();

	/**
	 * @var Action_Profile[]
	 */
	private $actions = array();

	/**
	 * @var array key => [ meta key, key inside meta, rule ]
	 */
	private $settings = array();

	/**
	 * @var bool
	 */
	private $booted = false;

	public function boot() {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		Core_Profiles::register( $this );
		Action_Profiles::register( $this );

		/**
		 * Register additional authoring profiles.
		 *
		 * @param Registry $registry
		 */
		do_action( 'jet-form-builder/form-api/register-profiles', $this );

		// Only actions registered on this site by JetFormBuilder or an official plugin are authorable.
		$registered = Raw_Settings::registered();
		foreach ( array_keys( $this->actions ) as $type ) {
			if ( ! isset( $registered[ $type ] ) ) {
				unset( $this->actions[ $type ] );
			}
		}
		// Every other such action can be authored with raw settings.
		foreach ( $registered as $type => $label ) {
			if ( isset( $this->actions[ $type ] ) ) {
				$this->actions[ $type ]->set_label( $label );
				continue;
			}
			$this->actions[ $type ] = new Action_Profile(
				$type,
				array(
					'raw'             => true,
					'label'           => $label,
					'external_effect' => true,
				)
			);
		}
	}

	public function register_block( string $name, array $args ) {
		$this->blocks[ $name ] = new Block_Profile( $name, $args );
	}

	/**
	 * A form setting stored as one key of a JSON meta object (for example `_jf_args`).
	 */
	public function register_setting( string $key, string $meta_key, string $meta_path, array $rule ) {
		$this->settings[ $key ] = array( $meta_key, $meta_path, $rule );
	}

	public function settings(): array {
		$this->boot();

		return $this->settings;
	}

	public function register_action( string $type, array $args ) {
		$this->actions[ $type ] = new Action_Profile( $type, $args );
	}

	/**
	 * Profile of a registered and available block, or null when the block is opaque.
	 */
	public function block( $name ) {
		$this->boot();

		if ( ! is_string( $name ) || ! isset( $this->blocks[ $name ] ) ) {
			return null;
		}

		return $this->blocks[ $name ]->is_available() ? $this->blocks[ $name ] : null;
	}

	/**
	 * Profile for a concrete stored node. Core blocks with formatting or settings beyond the
	 * profile are not canonical and are treated as opaque.
	 */
	public function node_profile( array $node ) {
		$profile = $this->block( $node['blockName'] ?? null );

		if ( $profile && Static_Markup::handles( $node['blockName'] )
			&& empty( $node['__dirty'] )
			&& 0 !== strpos( (string) ( $node['__id'] ?? '' ), 'n' )
			&& ! Static_Markup::is_canonical( $node ) ) {
			return null;
		}

		return $profile;
	}

	/**
	 * @return Block_Profile[]
	 */
	public function blocks(): array {
		$this->boot();

		return array_filter(
			$this->blocks,
			function ( Block_Profile $profile ) {
				return $profile->is_available();
			}
		);
	}

	public function action( $type ) {
		$this->boot();

		return is_string( $type ) && isset( $this->actions[ $type ] ) ? $this->actions[ $type ] : null;
	}

	/**
	 * @return Action_Profile[]
	 */
	public function actions(): array {
		$this->boot();

		return $this->actions;
	}

	/**
	 * Fingerprint of the authoring contract; a plan is rejected at apply time if it changed.
	 */
	public function fingerprint(): string {
		$parts = array();

		foreach ( $this->blocks() as $name => $profile ) {
			$parts[] = "b:{$name}:{$profile->version()}";
		}
		foreach ( $this->actions() as $type => $profile ) {
			$parts[] = "a:{$type}:{$profile->version()}";
		}
		foreach ( array_keys( $this->settings() ) as $key ) {
			$parts[] = "s:{$key}";
		}
		sort( $parts );

		return substr( hash( 'sha256', implode( '|', $parts ) ), 0, 16 );
	}
}
