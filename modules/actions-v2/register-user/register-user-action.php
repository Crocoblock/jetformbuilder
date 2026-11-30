<?php

namespace JFB_Modules\Actions_V2\Register_User;

use Jet_Form_Builder\Actions\Action_Handler;
use JFB_Modules\Actions_V2\Update_User\Properties\User_Meta_Property;
use Jet_Form_Builder\Actions\Types\Base;
use Jet_Form_Builder\Classes\Tools;
use Jet_Form_Builder\Classes\Value_Normalizers\Single_Value_As_Array;
use Jet_Form_Builder\Exceptions\Action_Exception;
use JFB_Compatibility\Jet_Engine\User_Repeater_Separate_Fields;

/**
 * Define Base_Type class
 */
class Register_User_Action extends Base {

	/**
	 * Set only in code (never from form settings), e.g. when an admin has
	 * approved a held registration via "Verify manually".
	 *
	 * @var bool
	 */
	private $approved_registration = false;

	public function mark_approved_registration() {
		$this->approved_registration = true;
	}

	public function get_name() {
		return __( 'Register User', 'jet-form-builder' );
	}

	public function get_id() {
		return 'register_user';
	}

	/**
	 * @throws Action_Exception
	 */
	public function can_register() {
		$allow_register    = $this->settings['allow_register'] ?? false;
		$role_can_register = $this->settings['role_can_register'] ?? false;

		// An approved registration skips only the "who may register users"
		// role gate; the allow_register=false (existing-user) path is kept.
		$check_role = $allow_register && ! $this->approved_registration;

		if ( $check_role && ! $role_can_register ) {
			throw new Action_Exception( 'failed', '`role_can_register` is empty' );
		}

		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();

			if ( $check_role && ! in_array( $role_can_register, $user->roles, true ) ) {
				throw new Action_Exception( 'not_enough_cap' );
			}

			if ( ! $allow_register ) {
				if ( isset( $this->settings['add_user_id'] ) && $this->settings['add_user_id'] ) {
					jet_fb_action_handler()->response_data['user_id'] = (int) $user->ID;
					jet_fb_context()->update_request( $user->ID, 'user_id' );
					return false;
				}

				throw new Action_Exception( 'already_logged_in' );
			}
		} elseif ( $check_role ) {
			throw new Action_Exception( 'not_logged_in' );
		}

		return true;
	}

	/**
	 * @param array $request
	 * @param Action_Handler $handler
	 *
	 * @return mixed|void
	 * @throws Action_Exception
	 */
	public function do_action( array $request, Action_Handler $handler ) {
		if ( ! $this->can_register() ) {
			return;
		}

		$fields_map = ! empty( $this->settings['fields_map'] ) ? $this->settings['fields_map'] : array();

		// Prepare fields
		$username       = false;
		$email          = false;
		$password       = false;
		$fname          = false;
		$lname          = false;
		$user_url       = false;
		$remember_field = $this->settings['remember_me_field'] ?? '';
		$is_remember    = ! empty( $request[ $remember_field ] );

		// If fields map for login, password or email is not set - abort but allow submit form (its not user fault)
		if ( empty( $fields_map['login'] ) || empty( $fields_map['email'] ) || empty( $fields_map['password'] ) ) {
			return;
		}

		/**
		 * Validate username
		 */
		$raw_username = ! empty( $request[ $fields_map['login'] ] ) ? $request[ $fields_map['login'] ] : false;

		if ( ! $raw_username ) {
			throw new Action_Exception( 'empty_username' );
		}

		$username = sanitize_user( $raw_username );

		if ( $username !== $raw_username ) {
			throw new Action_Exception( 'sanitize_user' );
		}

		if ( username_exists( $username ) ) {
			throw new Action_Exception( 'username_exists' );
		}
		// username - ok

		/**
		 * Validate email
		 */
		$raw_email = ! empty( $request[ $fields_map['email'] ] ) ? $request[ $fields_map['email'] ] : false;

		if ( ! $raw_email ) {
			throw new Action_Exception( 'empty_email' );
		}

		$email = sanitize_email( $raw_email );

		if ( $email !== $raw_email ) {
			throw new Action_Exception( 'empty_email' );
		}

		if ( email_exists( $email ) ) {

			throw new Action_Exception( 'email_exists' );
		}
		// email - ok

		/**
		 * Validate password
		 */
		$password = ! empty( $request[ $fields_map['password'] ] ) ? $request[ $fields_map['password'] ] : false;

		if ( ! $password ) {
			throw new Action_Exception( 'empty_password' );
		}

		$is_password_hashed = Tools::is_wp_password_hash( $password );

		if ( ! empty( $fields_map['confirm_password'] ) ) {
			// Skip password validation for GATEWAY.SUCCESS event - passwords were already validated during form submission
			$is_gateway_success = jet_fb_events()->is_current( 'GATEWAY.SUCCESS' );
			$is_gateway_failed  = jet_fb_events()->is_current( 'GATEWAY.FAILED' );

			if ( $is_gateway_success || $is_gateway_failed || $is_password_hashed ) {
				$confirm_password = $password;
			} else {
				$confirm_password = ! empty( $request[ $fields_map['confirm_password'] ] ) ? $request[ $fields_map['confirm_password'] ] : false;

				if ( $confirm_password !== $password ) {
					throw new Action_Exception( 'password_mismatch' );
				}
			}
		}
		// password - ok
		if ( ! empty( $fields_map['first_name'] ) ) {
			$fname = ! empty( $request[ $fields_map['first_name'] ] ) ? $request[ $fields_map['first_name'] ] : false;
		}

		if ( ! empty( $fields_map['last_name'] ) ) {
			$lname = ! empty( $request[ $fields_map['last_name'] ] ) ? $request[ $fields_map['last_name'] ] : false;
		}

		if ( ! empty( $fields_map['user_url'] ) ) {
			$user_url = ! empty( $request[ $fields_map['user_url'] ] ) ? $request[ $fields_map['user_url'] ] : false;
		}

		$metafields_map = ! empty( $this->settings['meta_fields_map'] ) ? $this->settings['meta_fields_map'] : array();
		$single_value_as_array = Single_Value_As_Array::prepare_flags(
			$this->settings['single_value_as_array'] ?? array()
		);

		$metadata = array();

		if ( ! empty( $metafields_map ) ) {
			foreach ( $metafields_map as $form_field => $meta_field ) {
				/**
				 * We need this because WordPress automatically use this on insert to the database
				 */
				$meta_field = remove_accents( $meta_field );
				/**
				 * @since 3.1.6
				 */
				if ( User_Meta_Property::is_restricted_key( $meta_field ) ) {
					continue;
				}
				if ( array_key_exists( $form_field, $request ) ) {
					$metadata[ $meta_field ] = Single_Value_As_Array::maybe_wrap(
						$request[ $form_field ],
						$form_field,
						$single_value_as_array
					);
				}
			}
		}

		$userarr = array(
			'user_pass'  => $password,
			'user_login' => $username,
			'user_email' => $email,
			'first_name' => $fname,
			'last_name'  => $lname,
			'user_url'   => $user_url,
		);

		$user_roles = isset( $this->settings['user_role'] ) ? Tools::get_array_of_user_roles( $this->settings['user_role'] ) : '';

		if ( ! empty( $user_roles ) ) {
			$main_role = Tools::get_main_user_role_by_priority( $user_roles );
			if ( ! empty( $main_role ) ) {
				$userarr['role'] = $main_role;
			}
		}

		$user_id = wp_insert_user( $userarr );

		if ( ! is_wp_error( $user_id ) ) {

			if ( ! empty( $user_roles ) ) {
				$user = new \WP_User( $user_id );
				foreach ( $user_roles as $role ) {
					if ( $role !== $main_role && 'administrator' !== $role ) {
						$user->add_role( $role );
					}
				}
			}

			if ( $is_password_hashed ) {
				global $wpdb;

				$wpdb->update(
					$wpdb->users,
					array( 'user_pass' => $password ),
					array( 'ID' => $user_id ),
					array( '%s' ),
					array( '%d' )
				);
			}

			if ( ! empty( $metadata ) ) {
				foreach ( $metadata as $meta_key => $meta_value ) {

					if ( $this->is_repeater_val( $meta_value ) ) {

						$prepared_value = array();

						foreach ( $meta_value as $index => $row ) {

							$prepared_row = array();

							foreach ( $row as $item_key => $item_value ) {

								$item_key = ! empty( $metafields_map[ $item_key ] ) ? Tools::sanitize_text_field( $metafields_map[ $item_key ] ) : $item_key;

								$prepared_row[ $item_key ] = $item_value;
							}

							$prepared_value[ 'item-' . $index ] = $prepared_row;
						}

						$meta_value = $prepared_value;
					}

					update_user_meta( $user_id, $meta_key, $meta_value );

					// Sync must mirror the value actually persisted (post sanitize_meta(), post any
					// update_user_metadata short-circuit filter), not the pre-write $meta_value built
					// by the flattening loop above - otherwise a mutating sanitizer or a rejected
					// write can desync the separate-field rows from what is genuinely stored.
					$stored_meta_value = get_user_meta( $user_id, $meta_key, true );

					User_Repeater_Separate_Fields::sync( (int) $user_id, $meta_key, $stored_meta_value, User_Meta_Property::get_restricted_keys() );
				}
			}

			if ( ! empty( $this->settings['log_in'] ) ) {

				if ( $is_password_hashed ) {
					// Clear user cache to ensure fresh data
					clean_user_cache( $user_id );

					// Get fresh user object
					$user_obj = get_userdata( $user_id );

					if ( $user_obj ) {
						// Set current user first
						wp_set_current_user( $user_id, $user_obj->user_login );

						wp_set_auth_cookie( $user_id, $is_remember, is_ssl() );
						// Trigger wp_login action for compatibility with other plugins
						do_action( 'wp_login', $user_obj->user_login, $user_obj );
					}
				} else {
					$user = wp_signon(
						array(
							'user_login'    => $username,
							'user_password' => $password,
							'remember'      => $is_remember,
						)
					);

					if ( ! is_wp_error( $user ) ) {
						wp_set_current_user( $user->ID );
					}
				}
			}

			if ( ! empty( $this->settings['add_user_id'] ) && $this->settings['add_user_id'] ) {
				$handler->response_data['user_id'] = $user_id;
				jet_fb_context()->update_request( $user_id, 'user_id' );
			}
		} else {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new Action_Exception( 'failed', $userarr );
		}
	}



}
