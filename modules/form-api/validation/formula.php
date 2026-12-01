<?php

namespace JFB_Modules\Form_Api\Validation;

// Exceptions are internal parse errors: they are caught in parse() and returned as data, never printed.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Static parser for the authorable subset of Calculated Field formulas.
 *
 * Grammar (never evaluated):
 *   expr    := term ( ( "+" | "-" ) term )*
 *   term    := unary ( ( "*" | "/" | "%" ) unary )*
 *   unary   := ( "+" | "-" ) unary | primary
 *   primary := number | "%field_name%" | Math.fn "(" args ")" | "(" expr ")"
 *
 * Anything outside this subset (strings, comparisons, filters, other JavaScript) is reported
 * as unsupported: saved formulas stay valid for JetFormBuilder, but cannot be authored here.
 */
final class Formula {

	const MAX_LENGTH = 2000;
	const MAX_DEPTH  = 32;

	/**
	 * Supported Math methods with [ min, max ] argument counts.
	 */
	const MATH = array(
		'abs'   => array( 1, 1 ),
		'ceil'  => array( 1, 1 ),
		'floor' => array( 1, 1 ),
		'round' => array( 1, 1 ),
		'trunc' => array( 1, 1 ),
		'sign'  => array( 1, 1 ),
		'sqrt'  => array( 1, 1 ),
		'pow'   => array( 2, 2 ),
		'min'   => array( 1, 32 ),
		'max'   => array( 1, 32 ),
	);

	/**
	 * @var array[] Tokens: [ type, value, offset ].
	 */
	private $tokens = array();

	/**
	 * @var int
	 */
	private $position = 0;

	/**
	 * @var string[]
	 */
	private $references = array();

	/**
	 * @return array { valid: bool, references: string[], error: string|null }
	 * @throws \InvalidArgumentException Never: parse errors are caught and returned in the result.
	 */
	public static function parse( string $formula ): array {
		$parser = new self();

		try {
			if ( '' === trim( $formula ) ) {
				throw new \InvalidArgumentException( 'Formula is empty.' );
			}
			if ( strlen( $formula ) > self::MAX_LENGTH ) {
				throw new \InvalidArgumentException( 'Formula is longer than ' . self::MAX_LENGTH . ' bytes.' );
			}
			$parser->tokenize( $formula );
			$parser->expression( 0 );
			if ( $parser->position < count( $parser->tokens ) ) {
				$parser->fail( 'Unexpected token' );
			}
		} catch ( \InvalidArgumentException $error ) {
			return array(
				'valid'      => false,
				'references' => array(),
				'error'      => $error->getMessage(),
			);
		}

		return array(
			'valid'      => true,
			'references' => array_values( array_unique( $parser->references ) ),
			'error'      => null,
		);
	}

	private function tokenize( string $formula ) {
		$offset = 0;
		$length = strlen( $formula );

		while ( $offset < $length ) {
			$rest = substr( $formula, $offset );

			if ( preg_match( '/^\s+/', $rest, $match ) ) {
				$offset += strlen( $match[0] );
				continue;
			}
			if ( preg_match( '/^%([a-z][a-z0-9_]{0,63})%/', $rest, $match ) ) {
				$this->tokens[] = array( 'macro', $match[1], $offset );
			} elseif ( preg_match( '/^(?:\d+(?:\.\d+)?|\.\d+)/', $rest, $match ) ) {
				$this->tokens[] = array( 'number', $match[0], $offset );
			} elseif ( preg_match( '/^Math\.([a-z]+)/', $rest, $match ) ) {
				if ( ! isset( self::MATH[ $match[1] ] ) ) {
					throw new \InvalidArgumentException( "Math.{$match[1]} is not supported (offset {$offset})." );
				}
				$this->tokens[] = array( 'math', $match[1], $offset );
			} elseif ( false !== strpos( '+-*/%(),', $rest[0] ) ) {
				$match          = array( $rest[0] );
				$this->tokens[] = array( $rest[0], $rest[0], $offset );
			} else {
				throw new \InvalidArgumentException( "Unsupported syntax at offset {$offset}." );
			}
			$offset += strlen( $match[0] );
		}
	}

	private function expression( int $depth ) {
		$this->guard( $depth );
		$this->term( $depth );
		while ( $this->accept( '+' ) || $this->accept( '-' ) ) {
			$this->term( $depth );
		}
	}

	private function term( int $depth ) {
		$this->unary( $depth );
		while ( $this->accept( '*' ) || $this->accept( '/' ) || $this->accept( '%' ) ) {
			$this->unary( $depth );
		}
	}

	private function unary( int $depth ) {
		$this->guard( $depth );
		if ( $this->accept( '+' ) || $this->accept( '-' ) ) {
			$this->unary( $depth + 1 );
			return;
		}
		$this->primary( $depth );
	}

	private function primary( int $depth ) {
		$token = $this->tokens[ $this->position ] ?? null;

		if ( ! $token ) {
			$this->fail( 'Unexpected end of formula' );
		}
		++$this->position;

		switch ( $token[0] ) {
			case 'number':
				return;
			case 'macro':
				$this->references[] = $token[1];
				return;
			case '(':
				$this->expression( $depth + 1 );
				$this->expect( ')' );
				return;
			case 'math':
				$this->call( $token, $depth );
				return;
		}

		--$this->position;
		$this->fail( 'Unexpected token' );
	}

	private function call( array $token, int $depth ) {
		$this->expect( '(' );
		$count = 0;

		if ( ! $this->accept( ')' ) ) {
			do {
				if ( $count > 0 && $this->accept( ')' ) ) {
					// A trailing comma is allowed by JavaScript.
					--$this->position;
					break;
				}
				$this->expression( $depth + 1 );
				++$count;
			} while ( $this->accept( ',' ) );
			$this->expect( ')' );
		}

		list( $min, $max ) = self::MATH[ $token[1] ];
		if ( $count < $min || $count > $max ) {
			throw new \InvalidArgumentException( "Math.{$token[1]} takes {$min}" . ( $min === $max ? '' : "-{$max}" ) . " argument(s), got {$count} (offset {$token[2]})." );
		}
	}

	private function accept( string $type ): bool {
		if ( ( $this->tokens[ $this->position ][0] ?? null ) === $type ) {
			++$this->position;
			return true;
		}

		return false;
	}

	private function expect( string $type ) {
		if ( ! $this->accept( $type ) ) {
			$this->fail( "Expected \"{$type}\"" );
		}
	}

	private function guard( int $depth ) {
		if ( $depth > self::MAX_DEPTH ) {
			throw new \InvalidArgumentException( 'Formula is nested too deeply.' );
		}
	}

	private function fail( string $message ) {
		$token  = $this->tokens[ $this->position ] ?? null;
		$offset = $token ? $token[2] : 'end';

		throw new \InvalidArgumentException( "{$message} at offset {$offset}." );
	}
}
