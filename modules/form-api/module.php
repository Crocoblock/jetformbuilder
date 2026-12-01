<?php

namespace JFB_Modules\Form_Api;

use JFB_Components\Module\Base_Module_It;
use JFB_Modules\Form_Api\Abilities\Abilities;
use JFB_Modules\Form_Api\Review\Review;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Form API: read, validate, plan and apply form changes through a versioned PHP contract.
 *
 * Registers WordPress abilities when the Abilities API is available. Transport (MCP)
 * stays outside of JetFormBuilder.
 *
 * @since 3.7.0
 */
final class Module implements Base_Module_It {

	/**
	 * @var Api|null
	 */
	private $api;

	public function rep_item_id() {
		return 'form-api';
	}

	public function condition(): bool {
		return true;
	}

	public function init_hooks() {
		add_action( 'wp_abilities_api_categories_init', array( Abilities::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( Abilities::class, 'register' ) );
		Review::init_hooks();
	}

	public function remove_hooks() {
		remove_action( 'wp_abilities_api_categories_init', array( Abilities::class, 'register_category' ) );
		remove_action( 'wp_abilities_api_init', array( Abilities::class, 'register' ) );
		Review::remove_hooks();
	}

	public function get_api(): Api {
		if ( null === $this->api ) {
			$this->api = new Api();
		}

		return $this->api;
	}
}
