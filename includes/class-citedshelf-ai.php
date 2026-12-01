<?php
/**
 * Calls AI assistants. Uses the WordPress AI Client (Settings → Connectors)
 * when the site has a provider connected, and falls back to the store
 * owner's own API key saved in CitedShelf (e.g. for Perplexity).
 *
 * Two jobs:
 *  - ask():  a shopper-style question with live web search, returning the
 *            answer text and the web sources it cited (visibility tracking);
 *  - json(): a structured rewrite of product data (enrichment).
 *
 * Nothing is sent unless the owner has opted in under Settings.
 *
 * @package CitedShelf
 */

defined( 'ABSPATH' ) || exit;

/**
 * AI provider client.
 */
class CitedShelf_AI {

	/**
	 * Human labels.
	 *
	 * @return array
	 */
	public static function labels() {
		return array(
			'openai'     => 'ChatGPT',
			'gemini'     => 'Gemini',
			'perplexity' => 'Perplexity',
		);
	}

	/**
	 * Ask a shopping question with web search on.
	 *
	 * @param string $provider openai|gemini|perplexity.
	 * @param string $question Shopper question.
	 * @return array|WP_Error { text:string, sources:string[] }
	 */
	public static function ask( $provider, $question ) {
		if ( ! CitedShelf_Settings::get( 'consent' ) ) {
			return new WP_Error( 'citedshelf_no_consent', __( 'Turn on AI features in CitedShelf → Settings first.', 'citedshelf' ) );
		}
		$prompt = self::shopper_prompt( $question );

		// Preferred: the WordPress AI Client, with the provider the site owner set up under Settings → Connectors.
		if ( self::core_available( $provider ) ) {
			return self::ask_core( $provider, $prompt );
		}

		// Fallback: a key saved in CitedShelf (needed for Perplexity, which has no WordPress connector).
		$key = (string) CitedShelf_Settings::get( $provider . '_key' );
		if ( '' === $key ) {
			return new WP_Error( 'citedshelf_no_key', __( 'This assistant is not connected. Connect it under Settings → Connectors, or add a key in CitedShelf → Settings.', 'citedshelf' ) );
		}
		switch ( $provider ) {
			case 'openai':
				return self::ask_openai( $key, $prompt );
			case 'gemini':
				return self::ask_gemini( $key, $prompt );
			case 'perplexity':
				return self::ask_perplexity( $key, $prompt );
		}
		return new WP_Error( 'citedshelf_provider', __( 'Unknown assistant.', 'citedshelf' ) );
	}

	/**
	 * WordPress AI Client provider ID for each assistant.
	 *
	 * @param string $provider openai|gemini|perplexity.
	 * @return string Empty when the assistant has no WordPress connector.
	 */
	public static function core_id( $provider ) {
		$map = array(
			'openai' => 'openai',
			'gemini' => 'google',
		);
		return isset( $map[ $provider ] ) ? $map[ $provider ] : '';
	}

	/**
	 * Whether the WordPress AI Client (WordPress 7.0+) can generate text,
	 * optionally with a specific assistant's provider.
	 *
	 * @param string $provider Optional. openai|gemini. Empty for any provider.
	 * @return bool
	 */
	public static function core_available( $provider = '' ) {
		static $cache = array();
		if ( isset( $cache[ $provider ] ) ) {
			return $cache[ $provider ];
		}
		$ok = false;
		if ( function_exists( 'wp_ai_client_prompt' ) && function_exists( 'wp_supports_ai' ) && wp_supports_ai() ) {
			$id = '' === $provider ? '' : self::core_id( $provider );
			if ( '' === $provider || '' !== $id ) {
				try {
					if ( '' !== $id ) {
						// A specific assistant: its provider must be installed and configured.
						$registry = \WordPress\AiClient\AiClient::defaultRegistry();
						$ok       = $registry->hasProvider( $id ) && $registry->isProviderConfigured( $id );
					} else {
						$ok = true === wp_ai_client_prompt( 'OK' )->is_supported_for_text_generation();
					}
				} catch ( Throwable $e ) {
					$ok = false;
				}
			}
		}
		$cache[ $provider ] = $ok;
		return $ok;
	}

	/**
	 * Ask through the WordPress AI Client with web search on.
	 *
	 * @param string $provider openai|gemini.
	 * @param string $prompt   Prompt.
	 * @return array|WP_Error
	 */
	private static function ask_core( $provider, $prompt ) {
		try {
			$builder = wp_ai_client_prompt( $prompt )->using_provider( self::core_id( $provider ) );
			if ( class_exists( '\WordPress\AiClient\Tools\DTO\WebSearch' ) ) {
				$builder = $builder->using_web_search( new \WordPress\AiClient\Tools\DTO\WebSearch() );
			}
			$result = $builder->generate_text_result();
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$text    = $result->toText();
			$sources = self::find_urls( $result->getAdditionalData() );
		} catch ( Throwable $e ) {
			return new WP_Error( 'citedshelf_core', $e->getMessage() );
		}
		// Links written into the answer also count as cited sources.
		if ( preg_match_all( '#https?://[^\s\)\]<>"\']+#i', (string) $text, $m ) ) {
			$sources = array_merge( $sources, $m[0] );
		}
		return self::result( $text, $sources );
	}

	/**
	 * Collect URLs from provider metadata (citations, grounding sources).
	 *
	 * @param mixed $data Data.
	 * @param int   $depth Recursion depth.
	 * @return string[]
	 */
	private static function find_urls( $data, $depth = 0 ) {
		$out = array();
		if ( $depth > 6 || ! is_array( $data ) ) {
			return $out;
		}
		foreach ( $data as $k => $v ) {
			if ( is_string( $v ) && in_array( $k, array( 'url', 'uri' ), true ) && preg_match( '#^https?://#i', $v ) ) {
				$out[] = $v;
			} elseif ( is_array( $v ) ) {
				$out = array_merge( $out, self::find_urls( $v, $depth + 1 ) );
			}
		}
		return $out;
	}

	/**
	 * Wrap a question the way a shopper would ask it, with location context.
	 *
	 * @param string $question Question.
	 * @return string
	 */
	public static function shopper_prompt( $question ) {
		$question = trim( $question );
		$country  = trim( (string) CitedShelf_Settings::get( 'country' ) );
		if ( '' !== $country ) {
			/* translators: %s: country name. */
			$question .= ' ' . sprintf( __( '(I am shopping in %s.)', 'citedshelf' ), $country );
		}
		return $question;
	}

	/**
	 * OpenAI Responses API with the web search tool.
	 *
	 * @param string $key    Key.
	 * @param string $prompt Prompt.
	 * @return array|WP_Error
	 */
	private static function ask_openai( $key, $prompt ) {
		$data = self::post(
			'https://api.openai.com/v1/responses',
			array( 'Authorization' => 'Bearer ' . $key ),
			array(
				'model' => CitedShelf_Settings::get( 'openai_model' ),
				'input' => $prompt,
				'tools' => array( array( 'type' => 'web_search' ) ),
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$text    = '';
		$sources = array();
		foreach ( (array) ( $data['output'] ?? array() ) as $item ) {
			if ( 'message' !== ( $item['type'] ?? '' ) ) {
				continue;
			}
			foreach ( (array) ( $item['content'] ?? array() ) as $part ) {
				if ( 'output_text' === ( $part['type'] ?? '' ) ) {
					$text .= (string) ( $part['text'] ?? '' ) . "\n";
					foreach ( (array) ( $part['annotations'] ?? array() ) as $a ) {
						if ( ! empty( $a['url'] ) ) {
							$sources[] = (string) $a['url'];
						}
					}
				}
			}
		}
		return self::result( $text, $sources );
	}

	/**
	 * Gemini generateContent with Google Search grounding.
	 *
	 * @param string $key    Key.
	 * @param string $prompt Prompt.
	 * @return array|WP_Error
	 */
	private static function ask_gemini( $key, $prompt ) {
		$model = rawurlencode( (string) CitedShelf_Settings::get( 'gemini_model' ) );
		$data  = self::post(
			'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent',
			array( 'x-goog-api-key' => $key ),
			array(
				'contents' => array( array( 'parts' => array( array( 'text' => $prompt ) ) ) ),
				'tools'    => array( array( 'google_search' => new stdClass() ) ),
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$cand    = $data['candidates'][0] ?? array();
		$text    = '';
		$sources = array();
		foreach ( (array) ( $cand['content']['parts'] ?? array() ) as $part ) {
			$text .= (string) ( $part['text'] ?? '' );
		}
		foreach ( (array) ( $cand['groundingMetadata']['groundingChunks'] ?? array() ) as $chunk ) {
			// Gemini returns redirect URLs; the title holds the source domain.
			if ( ! empty( $chunk['web']['title'] ) && false !== strpos( $chunk['web']['title'], '.' ) ) {
				$sources[] = 'https://' . $chunk['web']['title'];
			} elseif ( ! empty( $chunk['web']['uri'] ) ) {
				$sources[] = (string) $chunk['web']['uri'];
			}
		}
		return self::result( $text, $sources );
	}

	/**
	 * Perplexity chat completions (search is built in).
	 *
	 * @param string $key    Key.
	 * @param string $prompt Prompt.
	 * @return array|WP_Error
	 */
	private static function ask_perplexity( $key, $prompt ) {
		$data = self::post(
			'https://api.perplexity.ai/chat/completions',
			array( 'Authorization' => 'Bearer ' . $key ),
			array(
				'model'    => CitedShelf_Settings::get( 'perplexity_model' ),
				'messages' => array(
					array(
						'role'    => 'user',
						'content' => $prompt,
					),
				),
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$text    = (string) ( $data['choices'][0]['message']['content'] ?? '' );
		$sources = array();
		foreach ( (array) ( $data['search_results'] ?? array() ) as $r ) {
			if ( ! empty( $r['url'] ) ) {
				$sources[] = (string) $r['url'];
			}
		}
		foreach ( (array) ( $data['citations'] ?? array() ) as $c ) {
			if ( is_string( $c ) ) {
				$sources[] = $c;
			}
		}
		return self::result( $text, $sources );
	}

	/**
	 * Get a JSON object back for a rewrite task.
	 *
	 * @param string $instructions System-style instructions.
	 * @param string $input        User content.
	 * @param array  $schema       JSON schema of the expected object.
	 * @return array|WP_Error Decoded object.
	 */
	public static function json( $instructions, $input, array $schema ) {
		if ( ! CitedShelf_Settings::get( 'consent' ) ) {
			return new WP_Error( 'citedshelf_no_consent', __( 'Turn on AI features in CitedShelf → Settings first.', 'citedshelf' ) );
		}
		$provider = (string) CitedShelf_Settings::get( 'enrich_provider' );

		// Preferred: the WordPress AI Client, limited to the providers named in the
		// consent text and readme (OpenAI, then Google). Other AI providers
		// connected to the site are never used, and the provider is always set
		// explicitly so WordPress cannot route the request anywhere else.
		$candidates = ( 'auto' === $provider || '' === $provider ) ? array( 'openai', 'gemini' ) : array( $provider );
		$core       = '';
		foreach ( $candidates as $candidate ) {
			if ( '' !== self::core_id( $candidate ) && self::core_available( $candidate ) ) {
				$core = $candidate;
				break;
			}
		}
		if ( '' !== $core ) {
			try {
				$raw = wp_ai_client_prompt( $input )
					->using_system_instruction( $instructions )
					->as_json_response( $schema )
					->using_provider( self::core_id( $core ) )
					->generate_text();
			} catch ( Throwable $e ) {
				$raw = new WP_Error( 'citedshelf_core', $e->getMessage() );
			}
			if ( is_wp_error( $raw ) ) {
				return $raw;
			}
			return self::decode_json( $raw );
		}

		// Fallback: a key saved in CitedShelf.
		$keyed = array_filter(
			array( 'openai', 'gemini' ),
			function ( $p ) {
				return '' !== (string) CitedShelf_Settings::get( $p . '_key' );
			}
		);
		if ( 'auto' === $provider || ! in_array( $provider, $keyed, true ) ) {
			$provider = in_array( 'openai', $keyed, true ) ? 'openai' : ( in_array( 'gemini', $keyed, true ) ? 'gemini' : '' );
		}
		if ( 'openai' === $provider ) {
			$data = self::post(
				'https://api.openai.com/v1/responses',
				array( 'Authorization' => 'Bearer ' . CitedShelf_Settings::get( 'openai_key' ) ),
				array(
					'model'        => CitedShelf_Settings::get( 'openai_model' ),
					'instructions' => $instructions,
					'input'        => $input,
					'text'         => array(
						'format' => array(
							'type'   => 'json_schema',
							'name'   => 'product_update',
							'schema' => $schema,
							'strict' => true,
						),
					),
				)
			);
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			$raw = '';
			foreach ( (array) ( $data['output'] ?? array() ) as $item ) {
				foreach ( (array) ( $item['content'] ?? array() ) as $part ) {
					if ( 'output_text' === ( $part['type'] ?? '' ) ) {
						$raw .= (string) $part['text'];
					}
				}
			}
		} elseif ( 'gemini' === $provider ) {
			$model = rawurlencode( (string) CitedShelf_Settings::get( 'gemini_model' ) );
			$data  = self::post(
				'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent',
				array( 'x-goog-api-key' => CitedShelf_Settings::get( 'gemini_key' ) ),
				array(
					'systemInstruction' => array( 'parts' => array( array( 'text' => $instructions ) ) ),
					'contents'          => array( array( 'parts' => array( array( 'text' => $input ) ) ) ),
					'generationConfig'  => array( 'responseMimeType' => 'application/json' ),
				)
			);
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			$raw = '';
			foreach ( (array) ( $data['candidates'][0]['content']['parts'] ?? array() ) as $part ) {
				$raw .= (string) ( $part['text'] ?? '' );
			}
		} else {
			return new WP_Error( 'citedshelf_no_key', __( 'Product improvement needs an AI provider. Connect one under Settings → Connectors, or add an OpenAI or Gemini key in CitedShelf → Settings.', 'citedshelf' ) );
		}
		return self::decode_json( $raw );
	}

	/**
	 * Decode a JSON answer, tolerating code fences.
	 *
	 * @param string $raw Raw text.
	 * @return array|WP_Error
	 */
	private static function decode_json( $raw ) {
		$raw = trim( preg_replace( '/^```(?:json)?|```$/m', '', (string) $raw ) );
		$obj = json_decode( $raw, true );
		if ( ! is_array( $obj ) ) {
			return new WP_Error( 'citedshelf_bad_json', __( 'The assistant returned an unreadable answer. Please try again.', 'citedshelf' ) );
		}
		return $obj;
	}

	/**
	 * Test a key with a tiny request.
	 *
	 * @param string $provider Provider.
	 * @return true|WP_Error
	 */
	public static function test( $provider ) {
		$r = self::ask( $provider, 'Reply with the single word OK.' );
		return is_wp_error( $r ) ? $r : true;
	}

	/**
	 * POST JSON and decode.
	 *
	 * @param string $url     URL.
	 * @param array  $headers Extra headers.
	 * @param array  $body    Body.
	 * @return array|WP_Error
	 */
	private static function post( $url, array $headers, array $body ) {
		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 45,
				'headers' => array_merge(
					array(
						'Content-Type' => 'application/json',
						'Accept'       => 'application/json',
					),
					$headers
				),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code >= 400 || ! is_array( $data ) ) {
			$msg = '';
			if ( is_array( $data ) ) {
				$err = $data['error'] ?? null;
				$msg = is_array( $err ) ? (string) ( $err['message'] ?? '' ) : (string) $err;
			}
			if ( '' === $msg ) {
				/* translators: %d: HTTP status code. */
				$msg = sprintf( __( 'The assistant returned an error (HTTP %d).', 'citedshelf' ), $code );
			}
			return new WP_Error( 'citedshelf_http', $msg, array( 'status' => $code ) );
		}
		return $data;
	}

	/**
	 * Normalise a result.
	 *
	 * @param string   $text    Text.
	 * @param string[] $sources URLs.
	 * @return array|WP_Error
	 */
	private static function result( $text, array $sources ) {
		$text = trim( (string) $text );
		if ( '' === $text ) {
			return new WP_Error( 'citedshelf_empty', __( 'The assistant returned an empty answer.', 'citedshelf' ) );
		}
		return array(
			'text'    => $text,
			'sources' => array_values( array_unique( array_filter( array_map( 'esc_url_raw', $sources ) ) ) ),
		);
	}
}
