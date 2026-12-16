<?php
/**
 * multilingual：AI 翻譯一頁（估價＋執行）
 *
 * 範圍只限「這一頁、這一個語言」：字串由本包自己從 TP 的原文↔文章關聯挑出來，只把這些字串送給供應商的
 * translate_batch( $texts, $target, $source )。不呼叫 ys-tp 的 discover_and_translate_post()／run_step()／
 * run_batch_for()（那些挑的是全站待翻最多的語言，費用沒有上限，規格 F2）。
 *
 * 供應商（規格 §7.1）：ys-tp ai_translate 模組可用就用它（YSTPAddonsProviderFactory::from_settings()）；
 * 否則 ys-AITranslate-via-Translatepress（依 translation_engine 建 API 物件）；都沒有→工具不註冊。
 *
 * 估價與執行分成兩個工具：核心的核准關卡在執行前、以整個 ability 為單位，若把 dry_run 放在同一個「永遠要核准」的工具，
 * 連估價都要管理員核准。估價（read）回傳字串數，執行工具要帶 expected_strings，核准單預覽就看得到筆數；
 * 執行時重算，超過 110% 就停下（規格 §7.4 #11 第 5 步）。
 *
 * 寫入走 YSMultilingualWriter（與 translations-update 同一條路），status 寫 1＝機器翻譯。
 * 人工審過（status 2）的字串永遠不送 AI、不被覆寫。API 金鑰不出現在任何輸出與稽核紀錄。
 *
 * @package YangSheep\MCP\Tools\Multilingual
 */

namespace YangSheep\MCP\Tools\Multilingual;

use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSMultilingualAi {

	/** 每批送給供應商的字串數。 */
	public const BATCH = 20;

	/** AI 可以重翻的狀態（不含 2 人工審過）。 */
	public const ALLOWED_STATUS = [ 0, 1, 3 ];

	/** 一次執行的時間預算（秒）：超過就不再開新批次，回報剩下多少。 */
	private const TIME_BUDGET = 45;

	/**
	 * 這個請求已經拿著的執行鎖（鎖名 => true）。同一篇同一語言同時只跑一個（避免重複花費）。
	 * 鎖用資料庫的 GET_LOCK（0.3.0-beta.1 前是 wp_options 的鎖列）：綁在資料庫連線上，請求結束或程序中斷時資料庫自己放掉，
	 * 不會留下要等過期的殘鎖，也不寫 wp_options。GET_LOCK 在同一條連線上可重入，所以同一請求裡另外自己記。
	 *
	 * @var array<string, bool>
	 */
	private static $held = [];

	/* ───────────── 純邏輯（selftest 測） ───────────── */

	/**
	 * 挑要翻的字串。
	 *
	 * @param array<int, array<string, mixed>> $rows           post_rows 的列。
	 * @param int[]                            $only_status    要翻的狀態。
	 * @param bool                             $include_shared 是否包含也用在其他頁的字串。
	 * @param int                              $max            上限。
	 * @return array{selected: array<int, array<string, mixed>>, matching: int}
	 */
	public static function select_candidates( array $rows, array $only_status, bool $include_shared, int $max ): array {
		$allowed  = array_values( array_intersect( $only_status, self::ALLOWED_STATUS ) );
		$matching = [];
		foreach ( $rows as $row ) {
			if ( '' === trim( (string) $row['original'] ) ) {
				continue;
			}
			if ( YSMultilingualEnv::BLOCK_DEPRECATED === (int) $row['block_type'] ) {
				continue;
			}
			if ( ! in_array( (int) $row['status'], $allowed, true ) ) {
				continue;
			}
			if ( ! $include_shared && (int) $row['shared_by_posts'] > 1 ) {
				continue;
			}
			$matching[] = $row;
		}
		return [
			'selected' => array_slice( $matching, 0, max( 0, $max ) ),
			'matching' => count( $matching ),
		];
	}

	/**
	 * 字元數（原文）。
	 *
	 * @param array<int, array<string, mixed>> $rows 列。
	 */
	public static function count_chars( array $rows ): int {
		$sum = 0;
		foreach ( $rows as $row ) {
			$sum += mb_strlen( (string) $row['original'] );
		}
		return $sum;
	}

	/**
	 * 執行時的字串數是否超過核准時的 110%。
	 *
	 * @param int $now      執行時要翻的筆數。
	 * @param int $approved 核准時的筆數（expected_strings）。
	 */
	public static function exceeds_estimate( int $now, int $approved ): bool {
		return $now > (int) floor( max( 0, $approved ) * 1.1 );
	}

	/**
	 * 驗證供應商回傳：清單要等長；鍵值（s0、s1…）要每個鍵都在。不符就整批丟棄。
	 *
	 * @param string[] $texts  送出的字串。
	 * @param mixed    $result 回傳。
	 * @return string[]|\WP_Error 與 $texts 同順序的譯文。
	 */
	public static function validate_batch( array $texts, $result ) {
		if ( ! is_array( $result ) ) {
			return new \WP_Error( 'provider_bad_result', 'AI 供應商回傳的格式不對，這批沒有寫入。' );
		}
		$texts = array_values( $texts );
		$out   = [];
		if ( \YangSheep\MCP\Security\YSCanonicalJson::is_list( $result ) ) { // PHP 8.0 相容（外掛最低支援 8.0）。
			if ( count( $result ) !== count( $texts ) ) {
				return new \WP_Error( 'provider_count_mismatch', 'AI 供應商回傳 ' . count( $result ) . ' 筆、送出 ' . count( $texts ) . ' 筆，筆數不同，這批沒有寫入。' );
			}
			$out = $result;
		} else {
			foreach ( array_keys( $texts ) as $i ) {
				if ( ! array_key_exists( 's' . $i, $result ) ) {
					return new \WP_Error( 'provider_count_mismatch', 'AI 供應商回傳少了第 ' . ( $i + 1 ) . ' 筆，這批沒有寫入。' );
				}
				$out[] = $result[ 's' . $i ];
			}
		}
		foreach ( $out as $value ) {
			if ( ! is_string( $value ) ) {
				return new \WP_Error( 'provider_bad_result', 'AI 供應商回傳含非文字的項目，這批沒有寫入。' );
			}
		}
		return array_values( $out );
	}

	/**
	 * 錯誤訊息去掉金鑰（設定的金鑰、網址 key=、常見金鑰格式）並截短。
	 *
	 * @param string $message 原訊息。
	 * @param string $secret  設定的金鑰（可空）。
	 */
	public static function redact_error( string $message, string $secret ): string {
		if ( '' !== $secret && strlen( $secret ) >= 6 ) {
			$message = str_replace( $secret, '[已遮蔽]', $message );
		}
		$message = (string) preg_replace( '/([?&](?:key|api_key|apikey|token)=)[^&\s"\']+/i', '$1[已遮蔽]', $message );
		$message = (string) preg_replace( '/\b(?:sk|pk|rk)-[A-Za-z0-9_\-]{6,}/', '[已遮蔽]', $message );
		$message = (string) preg_replace( '/\bAIza[0-9A-Za-z_\-]{10,}/', '[已遮蔽]', $message );
		$message = (string) preg_replace( '/\bBearer\s+[A-Za-z0-9._\-]{8,}/i', 'Bearer [已遮蔽]', $message );
		return mb_strlen( $message ) > 300 ? mb_substr( $message, 0, 300 ) . '…' : $message;
	}

	/* ───────────── 供應商 ───────────── */

	/**
	 * 目前可用的供應商資訊（不含金鑰）；沒有就 null。
	 *
	 * @return array{source: string, id: string, label: string, model: string}|null
	 */
	public static function provider_info(): ?array {
		$p = self::provider();
		return null === $p ? null : $p['info'];
	}

	/**
	 * 供應商：info（給輸出）、secret（只拿來遮蔽錯誤訊息）、call( texts, target, source )。
	 *
	 * @return array{info: array{source: string, id: string, label: string, model: string}, secret: string, call: callable}|null
	 */
	private static function provider(): ?array {
		// 1. ys-translatepress-addons 的 ai_translate 模組。
		if ( YSMultilingualEnv::ystp_module( 'ai_translate' ) && class_exists( YSMultilingualEnv::providers_class() ) ) {
			$factory = YSMultilingualEnv::providers_class();
			$id      = (string) YSMultilingualEnv::ystp_setting( 'ai_provider', 'openai' );
			$secret  = 'mock' === $id ? '' : (string) YSMultilingualEnv::ystp_setting( 'ai_key_' . $id, '' );
			$object  = ( 'mock' === $id || '' !== $secret ) ? $factory::from_settings() : null;
			if ( is_object( $object ) && method_exists( $object, 'translate_batch' ) ) {
				$model = (string) YSMultilingualEnv::ystp_setting( 'ai_model_' . $id, '' );
				if ( '' === $model && method_exists( $factory, 'models' ) ) {
					$models = (array) $factory::models( $id );
					$model  = (string) ( $models[0] ?? '' );
				}
				return [
					'info'   => [
						'source' => 'ys-translatepress-addons',
						'id'     => $id,
						'label'  => method_exists( $object, 'label' ) ? (string) $object->label() : $id,
						'model'  => 'mock' === $id ? '' : $model,
					],
					'secret' => $secret,
					'call'   => static fn( array $texts, string $target, string $source ) => $object->translate_batch( array_values( $texts ), $target, $source ),
				];
			}
		}
		// 2. ys-AITranslate-via-Translatepress。
		if ( defined( 'YS_AITP_VERSION' ) && class_exists( 'YS_AITP_Settings' ) ) {
			$engine = (string) \YS_AITP_Settings::get_option( 'translation_engine', 'gemini' );
			$class  = 'openai' === $engine ? 'YS_AITP_OpenAI_API' : 'YS_AITP_Gemini_API';
			if ( class_exists( $class ) ) {
				$api = new $class();
				if ( method_exists( $api, 'is_configured' ) && $api->is_configured() && method_exists( $api, 'translate_batch' ) ) {
					$key = 'openai' === $engine ? 'openai' : 'gemini';
					return [
						'info'   => [
							'source' => 'ys-aitranslate-via-translatepress',
							'id'     => $key,
							'label'  => 'openai' === $key ? 'OpenAI' : 'Google Gemini',
							'model'  => (string) \YS_AITP_Settings::get_option( $key . '_model', '' ),
						],
						'secret' => (string) \YS_AITP_Settings::get_option( $key . '_api_key', '' ),
						'call'   => static function ( array $texts, string $target, string $source ) use ( $api ) {
							$keyed = [];
							foreach ( array_values( $texts ) as $i => $text ) {
								$keyed[ 's' . $i ] = $text;
							}
							return $api->translate_batch( $keyed, $target, $source );
						},
					];
				}
			}
		}
		return null;
	}

	/* ───────────── 權限 ───────────── */

	/**
	 * AI 工具權限：manage_options＋TP 翻譯權限＋這篇 edit_post。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_use( $input = null ) {
		$check = YSPermission::cap( 'manage_options', '使用 AI 翻譯（會花 API 費用）' );
		if ( true !== $check ) {
			return $check;
		}
		return YSMultilingualStrings::can_translate_post( $input );
	}

	/* ───────────── 共用：挑字串 ───────────── */

	/**
	 * 依輸入挑字串。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function plan( $input ) {
		$post = YSMultilingualEnv::resolve_post( YSPermission::int_arg( $input, 'post_id' ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$language = YSMultilingualEnv::str_arg( $input, 'language' );
		$ok       = YSMultilingualEnv::check_target_language( $language );
		if ( true !== $ok ) {
			return $ok;
		}
		$only    = YSMultilingualEnv::status_arg( $input, 'only_status', [ 0 ] );
		$bad     = array_diff( $only, self::ALLOWED_STATUS );
		if ( [] !== $bad ) {
			return new \WP_Error( 'invalid_status', 'only_status 只能用 0（未翻譯）、1（機器翻譯）、3（相似譯文）；人工審過（2）的字串不會被 AI 覆寫。' );
		}
		$max     = YSMultilingualEnv::int_arg( $input, 'max_strings', 200, 1, 1000 );
		$shared  = ! ( is_array( $input ) && array_key_exists( 'include_shared', $input ) && false === (bool) $input['include_shared'] );
		$data    = YSMultilingualStrings::post_rows( $post->ID, $language );
		if ( [] === $data['rows'] ) {
			return new \WP_Error( 'not_discovered', '這篇還沒被 TranslatePress 偵測過，沒有字串可翻。請先呼叫 multilingual-post-discover。' );
		}
		$pick = self::select_candidates( $data['rows'], $only, $shared, $max );
		return [
			'post'           => $post,
			'language'       => $language,
			'only_status'    => $only,
			'max_strings'    => $max,
			'include_shared' => $shared,
			'selected'       => $pick['selected'],
			'matching'       => $pick['matching'],
		];
	}

	/* ───────────── 估價 ───────────── */

	/**
	 * multilingual-ai-translate-estimate：只算要翻幾筆、幾個字，不呼叫 AI。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function estimate( $input ) {
		$plan = self::plan( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$info     = self::provider_info();
		$strings  = count( $plan['selected'] );
		$shared   = count( array_filter( $plan['selected'], static fn( array $r ): bool => (int) $r['shared_by_posts'] > 1 ) );
		$warnings = [];
		if ( $shared > 0 ) {
			$warnings[] = '其中 ' . $shared . ' 筆也用在其他頁面，翻完那些頁面也會一起變（不想動就帶 include_shared: false）。';
		}
		if ( $plan['matching'] > $strings ) {
			$warnings[] = '符合條件的有 ' . $plan['matching'] . ' 筆，這次只翻前 ' . $strings . ' 筆（max_strings）。';
		}
		if ( YSMultilingualEnv::ystp_auto_ai_on() ) {
			$warnings[] = 'ys-translatepress-addons 的「存檔後自動 AI 翻譯」開著：之後任何文章存檔都會排程翻「全站」待翻字串，費用另計。';
		}
		return [
			'post'           => YSMultilingualEnv::post_summary( $plan['post'] ),
			'language'       => $plan['language'],
			'source'         => YSMultilingualEnv::default_language(),
			'only_status'    => $plan['only_status'],
			'include_shared' => $plan['include_shared'],
			'max_strings'    => $plan['max_strings'],
			'matching'       => $plan['matching'],
			'strings'        => $strings,
			'chars'          => self::count_chars( $plan['selected'] ),
			'batches'        => (int) ceil( $strings / self::BATCH ),
			'provider'       => $info,
			'estimated_cost' => null,
			'cost_note'      => '沒有供應商單價表，只回字元數；費用請依供應商與模型的價格估算。',
			'warnings'       => $warnings,
			'next'           => 0 === $strings
				? '沒有需要翻的字串。'
				: '先把筆數、字元數與供應商告訴使用者。使用者同意後呼叫 multilingual-ai-translate-post，參數同上並加 expected_strings: ' . $strings . '（需要管理員核准）。',
		];
	}

	/* ───────────── 執行 ───────────── */

	/**
	 * multilingual-ai-translate-post 的核准前驗證：參數、expected_strings 與目前筆數（110%）、供應商可用（執行時會再檢查一次）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_translate( $input = null ) {
		$expected = YSPermission::int_arg( $input, 'expected_strings' );
		if ( $expected < 1 ) {
			return new \WP_Error( 'expected_required', '要帶 expected_strings（multilingual-ai-translate-estimate 回傳的 strings）。' );
		}
		$plan = self::plan( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$now = count( $plan['selected'] );
		if ( self::exceeds_estimate( $now, $expected ) ) {
			return new \WP_Error( 'estimate_exceeded', '現在要翻 ' . $now . ' 筆，超過估價 ' . $expected . ' 筆的 110%。請重新估價（multilingual-ai-translate-estimate）再送。' );
		}
		if ( $now > 0 && null === self::provider() ) {
			return new \WP_Error( 'provider_unavailable', '找不到可用的 AI 供應商（ys-translatepress-addons 的 AI 翻譯模組或 ys-AITranslate 都沒有設定好）。' );
		}
		return true;
	}

	/**
	 * multilingual-ai-translate-post：照核准時的參數翻一頁一個語言。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function translate( $input ) {
		$expected = YSPermission::int_arg( $input, 'expected_strings' );
		if ( $expected < 1 ) {
			return new \WP_Error( 'expected_required', '要帶 expected_strings（multilingual-ai-translate-estimate 回傳的 strings）。' );
		}
		$plan = self::plan( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$selected = $plan['selected'];
		$now      = count( $selected );
		if ( self::exceeds_estimate( $now, $expected ) ) {
			return new \WP_Error( 'estimate_exceeded', '現在要翻 ' . $now . ' 筆，超過核准時 ' . $expected . ' 筆的 110%，沒有執行。請重新估價（multilingual-ai-translate-estimate）並送新的核准。' );
		}
		if ( 0 === $now ) {
			return [
				'post'       => YSMultilingualEnv::post_summary( $plan['post'] ),
				'language'   => $plan['language'],
				'translated' => 0,
				'note'       => '沒有需要翻的字串（可能已經有人翻好了）。',
			];
		}
		$provider = self::provider();
		if ( null === $provider ) {
			return new \WP_Error( 'provider_unavailable', '找不到可用的 AI 供應商（ys-translatepress-addons 的 AI 翻譯模組或 ys-AITranslate 都沒有設定好）。' );
		}

		$post_id  = (int) $plan['post']->ID;
		$language = $plan['language'];
		$lock     = self::lock_name( $post_id, $language );
		if ( ! self::acquire_lock( $lock ) ) {
			return new \WP_Error( 'ai_running', '這一頁的這個語言已經有一個翻譯在執行中，這次沒有開始新的翻譯。等那一個跑完再送一次。' );
		}
		// 拿到鎖之後立刻進 try（last030）：後面任何一行拋例外，finally 都會放鎖、清掉 $held（不然同一請求再也拿不到、別的連線要等連線結束）。
		try {
			$source  = YSMultilingualEnv::default_language();
			$start   = microtime( true );
			$stats   = [
				'translated' => 0,
				'unchanged'  => 0,
				'conflicts'  => 0,
				'failed'     => 0,
				'batches'    => 0,
			];
			$errors  = [];
			$stopped = '';
			$only    = $plan['only_status'];
			foreach ( array_chunk( $selected, self::BATCH ) as $batch ) {
				if ( microtime( true ) - $start > self::TIME_BUDGET ) {
					$stopped = 'time_budget';
					break;
				}
				// 送出前重讀：只翻現在仍是 only_status 的字串（期間有人翻好就略過，不花錢）。
				$fresh = YSMultilingualStrings::rows_for_originals( array_column( $batch, 'original_id' ), $language );
				$fresh = array_values( array_filter( $fresh, static fn( array $r ): bool => in_array( (int) $r['status'], $only, true ) ) );
				if ( [] === $fresh ) {
					continue;
				}
				$texts  = array_map( static fn( array $r ): string => (string) $r['original'], $fresh );
				$result = call_user_func( $provider['call'], $texts, $language, $source );
				++$stats['batches'];
				if ( is_wp_error( $result ) ) {
					$errors[] = 'AI 供應商回傳錯誤：' . self::redact_error( $result->get_error_message(), $provider['secret'] );
					$stats['failed'] += count( $fresh );
					$stopped          = 'provider_error';
					break;
				}
				$result = self::validate_batch( $texts, $result );
				if ( is_wp_error( $result ) ) {
					$errors[]         = $result->get_error_message();
					$stats['failed'] += count( $fresh );
					$stopped          = 'provider_bad_result';
					break;
				}
				$items = [];
				foreach ( $fresh as $i => $row ) {
					$text = trim( (string) $result[ $i ] );
					if ( '' === $text || $text === trim( (string) $row['original'] ) ) {
						++$stats['unchanged'];
						continue;
					}
					$items[] = [
						'original_id'         => (int) $row['original_id'],
						'translated'          => $text,
						'expected_translated' => (string) $row['translated'],
						'status'              => YSMultilingualEnv::STATUS_MACHINE,
					];
				}
				if ( [] === $items ) {
					continue;
				}
				$written = YSMultilingualWriter::apply( $language, $items );
				if ( is_wp_error( $written ) ) {
					$errors[] = $written->get_error_message();
					$stopped  = 'write_error';
					break;
				}
				$stats['translated'] += (int) $written['written'];
				$stats['failed']     += (int) $written['failed'];
				$stats['conflicts']  += count( $written['skipped_conflicts'] );
			}
		} finally {
			self::release_lock( $lock );
		}

		$remaining = self::select_candidates( YSMultilingualStrings::post_rows( $post_id, $language )['rows'], $only, $plan['include_shared'], PHP_INT_MAX )['matching'];
		$out       = [
			'post'           => YSMultilingualEnv::post_summary( $plan['post'] ),
			'language'       => $language,
			'provider'       => $provider['info'],
			'status_written' => YSMultilingualEnv::STATUS_MACHINE,
			'planned'        => $now,
			'remaining'      => $remaining,
			'errors'         => $errors,
		] + $stats;
		if ( '' !== $stopped ) {
			$out['stopped'] = $stopped;
			$out['hint']    = 'time_budget' === $stopped
				? '超過單次執行的時間預算，已停下。剩下的字串要重新估價並送新的核准。'
				: '已停下，沒有繼續送出後面的批次（避免重複花費）。';
		}
		if ( $stats['unchanged'] > 0 ) {
			$out['note'] = $stats['unchanged'] . ' 筆 AI 回傳和原文相同或空白，沒有寫入（維持未翻譯）。';
		}
		return $out;
	}

	/**
	 * 執行鎖的名稱：ys_mcp_ml_ai_<站台>_<blog>_<post_id>_<語言>。
	 * GET_LOCK 的鎖名是整台資料庫伺服器共用的，加上這個站台（資料庫名＋資料表前綴）的短雜湊，同一台伺服器上的別的站不會互卡
	 * （和結構化內容的寫入鎖 YSContentTools::lock_name() 同一個做法）。MySQL 鎖名最長 64 字，超過就改用整串的 md5。
	 *
	 * @param int    $post_id  文章 ID。
	 * @param string $language 語言代碼。
	 */
	public static function lock_name( int $post_id, string $language ): string {
		global $wpdb;
		$site = substr( md5( DB_NAME . '|' . $wpdb->base_prefix ), 0, 6 );
		$name = 'ys_mcp_ml_ai_' . $site . '_' . get_current_blog_id() . '_' . $post_id . '_' . strtolower( $language );
		return strlen( $name ) <= 64 ? $name : 'ys_mcp_ml_ai_' . md5( $name );
	}

	/**
	 * 拿執行鎖（GET_LOCK 不等待：別人在跑就立刻回 false，和原本的行為一樣）。同一請求已經拿著同一把也回 false。
	 *
	 * @param string $name 鎖名（lock_name()）。
	 */
	private static function acquire_lock( string $name ): bool {
		if ( isset( self::$held[ $name ] ) ) {
			return false;
		}
		// 讀寫分離的 drop-in 會把 SELECT GET_LOCK 送到副本，鎖就不互斥了：YSDbLock 先把讀取送主庫（sec030）。
		$got = \YangSheep\MCP\Database\YSDbLock::get( $name, 0 );
		if ( '1' !== (string) $got ) {
			return false; // 0＝別人拿著；NULL＝資料庫出錯。都不執行（不花錢）。
		}
		self::$held[ $name ] = true;
		return true;
	}

	/**
	 * 放掉執行鎖。
	 *
	 * @param string $name 鎖名。
	 */
	private static function release_lock( string $name ): void {
		unset( self::$held[ $name ] );
		\YangSheep\MCP\Database\YSDbLock::release( $name );
	}
}
