<?php

namespace JFB_Modules\Form_Api\Profiles;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Declares how one post-submit action may be authored.
 *
 * Arguments:
 * - `version`, `description`;
 * - `settings`        map of setting => rule (rules may add `required`);
 * - `defaults`        values written for omitted settings when an action is added;
 * - `fixed`           values always written and not editable (for example plain-text email);
 * - `required_when`   map of setting => [ other_setting, value ] for conditional requirements;
 * - `macro_settings`  settings whose `%field%` macros are checked against form fields;
 * - `external_effect` whether the action affects things outside the form (email, posts, users);
 * - `review`          callable( stored settings ): string[] lines for the pre-publish check (what to verify);
 * - `patterns`        map of key regex => rule for settings with dynamic keys (for example booking columns);
 * - `secrets`         settings hidden when read (API keys, webhook URLs); the mask cannot be written back;
 * - `single`          at most one such action per form, kept first (Verification);
 * - `no_conditions`   the action ignores conditions.
 */
final class Action_Profile {

	/**
	 * @var string
	 */
	private $type;

	/**
	 * @var array
	 */
	private $args;

	public function __construct( string $type, array $args ) {
		$this->type = $type;
		$this->args = array_merge(
			array(
				'version'         => 1,
				'description'     => '',
				'settings'        => array(),
				'defaults'        => array(),
				'fixed'           => array(),
				'required_when'   => array(),
				'macro_settings'  => array(),
				'external_effect' => false,
				'risks'           => array(),
				'review'          => null,
				'raw'             => false,
				'patterns'        => array(),
				'secrets'         => array(),
				'single'          => false,
				'no_conditions'   => false,
				'label'           => '',
			),
			$args
		);
	}

	public function set_label( string $label ) {
		$this->args['label'] = $label;
	}

	public function label(): string {
		return '' !== $this->args['label'] ? $this->args['label'] : $this->type;
	}

	public function type(): string {
		return $this->type;
	}

	public function version(): int {
		return (int) $this->args['version'];
	}

	public function settings(): array {
		return $this->args['settings'];
	}

	/**
	 * Rule for one setting key, including dynamic keys; null when the key is not authorable.
	 *
	 * @return array|null
	 */
	public function rule_for( string $key ) {
		if ( isset( $this->args['settings'][ $key ] ) ) {
			return $this->args['settings'][ $key ];
		}
		foreach ( $this->args['patterns'] as $pattern => $rule ) {
			if ( preg_match( $pattern, $key ) ) {
				return $rule;
			}
		}

		return null;
	}

	/**
	 * Rules for the static settings plus the dynamic keys present in stored settings.
	 */
	public function settings_for( array $stored ): array {
		$rules = $this->args['settings'];
		foreach ( array_keys( $stored ) as $key ) {
			if ( ! isset( $rules[ $key ] ) ) {
				$rule = $this->rule_for( (string) $key );
				if ( null !== $rule ) {
					$rules[ $key ] = $rule;
				}
			}
		}

		return $rules;
	}

	public function secrets(): array {
		return $this->args['secrets'];
	}

	public function is_single(): bool {
		return (bool) $this->args['single'];
	}

	public function allows_conditions(): bool {
		return ! $this->args['no_conditions'];
	}

	/**
	 * Stored settings as returned to clients: secrets masked.
	 */
	public function mask( array $stored ): array {
		foreach ( $this->secrets() as $key ) {
			if ( isset( $stored[ $key ] ) && '' !== $stored[ $key ] ) {
				$stored[ $key ] = Raw_Settings::MASK;
			}
		}

		return $stored;
	}

	public function defaults(): array {
		return $this->args['defaults'];
	}

	public function fixed(): array {
		return $this->args['fixed'];
	}

	public function required_when(): array {
		return $this->args['required_when'];
	}

	public function macro_settings(): array {
		return $this->args['macro_settings'];
	}

	/**
	 * [ setting, value or callable( setting value ): bool, risk ] rows reported for changed actions.
	 */
	public function risks(): array {
		return $this->args['risks'];
	}

	/**
	 * Lines a person must check before publishing, for the stored settings.
	 *
	 * @return string[]
	 */
	public function review( array $settings ): array {
		return is_callable( $this->args['review'] ) ? array_values( array_filter( (array) call_user_func( $this->args['review'], $settings ), 'strlen' ) ) : array();
	}

	/**
	 * No strict profile: settings are stored as given after structural checks (Raw_Settings).
	 */
	public function is_raw(): bool {
		return (bool) $this->args['raw'];
	}

	public function has_external_effect(): bool {
		return (bool) $this->args['external_effect'];
	}

	public function to_catalog(): array {
		$settings = array();

		foreach ( $this->settings() as $setting => $rule ) {
			$settings[ $setting ] = array_merge(
				Attribute_Rules::schema( $rule ),
				array( 'required' => ! empty( $rule['required'] ) ),
				array_key_exists( $setting, $this->defaults() ) ? array( 'default' => $this->defaults()[ $setting ] ) : array()
			);
		}

		if ( $this->is_raw() ) {
			return array(
				'type'             => $this->type,
				'label'            => $this->args['label'],
				'profile'          => 'raw',
				'description'      => 'No strict profile: settings are stored exactly as given (an object, as the WordPress form editor stores it) after structural checks, and the person must check every value before publishing. settings_on_site lists the keys and value types this action uses in existing forms of this site; follow that shape. Field names are not checked here.',
				'settings_on_site' => Raw_Settings::shape_on_site( $this->type ),
				'external_effect'  => true,
			);
		}

		foreach ( $this->args['patterns'] as $pattern => $rule ) {
			$settings[ $pattern ] = array_merge( Attribute_Rules::schema( $rule ), array( 'dynamic_key' => true ) );
		}

		return array(
			'type'            => $this->type,
			'label'           => $this->args['label'],
			'profile'         => 'strict',
			'secrets'         => $this->secrets(),
			'single'          => $this->is_single(),
			'version'         => $this->version(),
			'description'     => $this->args['description'],
			'settings'        => $settings,
			'required_when'   => $this->required_when(),
			'external_effect' => $this->has_external_effect(),
		);
	}
}
