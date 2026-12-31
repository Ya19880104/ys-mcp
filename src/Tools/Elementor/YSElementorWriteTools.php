<?php
/**
 * elementor 工具包：寫入（改內容、改樣式、插入、移動、複製、刪除、整頁替換）
 *
 * 共同流程（規格 §0.4）：prepare_write（鎖）→ 改樹 → YSElementorRules 檢查 → YSElementorDocument::save
 * （經 Elementor Document 存檔、讀回、失敗還原、修訂版、重產 CSS）。
 *
 * 樣式原則（規格 §2.3）：顏色與字型只收 Kit 的 id，寫成 __globals__ 參照；寫死的色碼、字型預設拒收
 * （filter ys_mcp_elementor_allow_literal 為 true 且輸入 allow_literal=true 時才照寫並警告）。
 * 間距可直接寫值（單位限 px／em／rem／%／vw／vh）。
 *
 * 動態標籤（1.4.0）：set-content 的 dynamic 參數、insert 與 page-write 元素上的 dynamic 鍵，由 YSElementorDynamic 檢查後組成
 * settings.__dynamic__；寫死樣式的守門看「套 dynamic 之前」的元素（原本的 __dynamic__ 指紋規則不變），元素規則看套用之後的；
 * 存檔後每個綁定都要讀回得到，對不上就還原。
 *
 * @package YangSheep\MCP\Tools\Elementor
 */

namespace YangSheep\MCP\Tools\Elementor;

defined( 'ABSPATH' ) || exit;

final class YSElementorWriteTools {

	/** insert 一次最多幾個元素（含子元素）。 */
	public const MAX_INSERT_NODES = 200;

	/** page-write 整頁最多幾個元素。 */
	public const MAX_PAGE_NODES = 5000;

	/** 裝置 → 控制項名稱後綴。 */
	private const DEVICES = [
		'desktop' => '',
		'tablet'  => '_tablet',
		'mobile'  => '_mobile',
	];

	/** 間距可用的單位。 */
	private const SPACING_UNITS = [ 'px', 'em', 'rem', '%', 'vw', 'vh' ];

	/** set-content 不收的鍵（Kit 參照與動態標籤走別的路）。 */
	private const RESERVED_KEYS = [ '__globals__', '__dynamic__' ];

	/* ───────────── 共用 ───────────── */

	/**
	 * 元素 ID 參數。
	 *
	 * @param mixed  $input 輸入。
	 * @param string $key   鍵。
	 */
	private static function id_arg( $input, string $key ): string {
		return is_array( $input ) && is_scalar( $input[ $key ] ?? null ) ? trim( (string) $input[ $key ] ) : '';
	}

	/**
	 * 某個裝置的控制項定義。Elementor 3.4 起裝置版本（_tablet、_mobile）不展開成獨立控制項，只在基本控制項上標 responsive
	 * （DEV 4.4.1 實測：heading 的 _padding 有、_padding_tablet 沒有），存檔時仍用「名稱_裝置」當鍵。
	 *
	 * @param array<string, array<string, mixed>> $controls 控制項。
	 * @param string                              $base     基本名稱。
	 * @param string                              $suffix   裝置後綴（桌機＝空字串）。
	 * @return array<string, mixed>|null
	 */
	private static function device_control( array $controls, string $base, string $suffix ): ?array {
		$ctl = $controls[ $base . $suffix ] ?? null; // 舊版 Elementor 會展開成獨立控制項。
		if ( is_array( $ctl ) ) {
			return $ctl;
		}
		if ( '' === $suffix ) {
			return null;
		}
		$ctl = $controls[ $base ] ?? null;
		return is_array( $ctl ) && array_key_exists( 'responsive', $ctl ) ? $ctl : null;
	}

	/**
	 * 上層的類型代稱（給 YSElementorRules::validate_nodes／parent_problem）。
	 *
	 * @param array<int, mixed> $tree        樹。
	 * @param int[]             $parent_path 上層路徑（[]＝頂層）。
	 */
	private static function kind_at( array $tree, array $parent_path ): ?string {
		if ( [] === $parent_path ) {
			return null;
		}
		$parent = YSElementorTree::node_at( $tree, $parent_path );
		if ( ! is_array( $parent ) ) {
			return null;
		}
		$el = (string) ( $parent['elType'] ?? '' );
		return 'widget' === $el ? 'widget:' . (string) ( $parent['widgetType'] ?? '' ) : $el;
	}

	/**
	 * 樹裡除了某棵子樹以外的 ID。
	 *
	 * @param array<int, mixed>    $tree    樹。
	 * @param array<string, mixed> $subtree 子樹。
	 * @return array<string, bool>
	 */
	private static function ids_except( array $tree, array $subtree ): array {
		return array_diff_key( YSElementorTree::collect_ids( $tree ), YSElementorTree::collect_ids( [ $subtree ] ) );
	}

	/**
	 * 新寫入內容的守門（原本就有的照指紋放行）：寫死的顏色與字型（管理員允許時轉成警告）、原始 __dynamic__、
	 * 1.4.0 起會自己取資料的元件的資料來源設定（YSElementorDataSources）、設定裡會讀資料的短代碼（YSShortcodeGuard，原本就有的照收並警告）。
	 * 後三種不管管理員允不允許寫死樣式都拒收。
	 *
	 * @param array<int, mixed>                             $nodes    要寫的元素。
	 * @param array<string, array{id: string, key: string}> $allowed  原本就有的指紋。
	 * @param string[]                                      $warnings 警告（會被加）。
	 * @param bool                                          $told     寫死樣式的警告呼叫的人已經寫過，不再加。
	 * @return true|\WP_Error
	 */
	private static function literal_gate( array $nodes, array $allowed, array &$warnings, bool $told = false ) {
		$literal = YSElementorRules::new_literals( $nodes, $allowed );
		$hard    = YSElementorDataSources::violations( $nodes, $allowed );
		$soft    = [];
		foreach ( $literal as $e ) {
			if ( in_array( $e['code'], [ 'literal_color_rejected', 'literal_font_rejected' ], true ) ) {
				$soft[] = $e;
			} else {
				$hard[] = $e;
			}
		}
		if ( [] !== $soft && YSElementorRules::literal_allowed() ) {
			foreach ( $told ? [] : $soft as $e ) {
				$warnings[] = sprintf( /* translators: %s: 說明 */ __( '（管理員已允許，照寫）%s', 'ys-mcp' ), $e['message'] );
			}
			$soft = [];
		}
		$errors = array_merge( $hard, $soft );
		if ( [] !== $errors ) {
			return YSElementorRules::to_error( $errors );
		}
		// 1.4.0：頁面上原本就有的會讀資料的短代碼（YSShortcodeGuard）照收，但要警告。
		foreach ( YSElementorRules::literal_fingerprints( $nodes ) as $fp => $where ) {
			if ( 0 === strpos( (string) $fp, YSElementorRules::SHORTCODE_FP ) && isset( $allowed[ $fp ] ) ) {
				$warnings[] = sprintf( /* translators: 1: 元素 ID 2: 設定 3: 短代碼 */ __( '元素 %1$s（%2$s）：既有內容含會讀資料的短代碼（頁面上原本就有，這次照收、沒有拿掉）：%3$s。', 'ys-mcp' ), $where['id'], $where['key'], $where['what'] ?? '' );
			}
		}
		return true;
	}

	/**
	 * 元素清單裡沒有合法 ID 的補上新 ID（重複的留給檢查擋）。
	 *
	 * @param array<int, mixed>   $nodes 元素清單。
	 * @param array<string, bool> $used  已用 ID（會被修改）。
	 * @return array<int, mixed>
	 */
	private static function fill_ids( array $nodes, array &$used ): array {
		$out = [];
		foreach ( array_values( $nodes ) as $node ) {
			if ( is_array( $node ) ) {
				$id = $node['id'] ?? null;
				$id = is_int( $id ) ? (string) $id : $id;
				if ( ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-z]{1,32}$/i', $id ) ) {
					do {
						$id = YSElementorTree::new_id();
					} while ( isset( $used[ $id ] ) );
					$node['id'] = $id;
				}
				$used[ $id ] = true;
				if ( ! isset( $node['settings'] ) ) {
					$node['settings'] = [];
				}
				$node['elements'] = isset( $node['elements'] ) && is_array( $node['elements'] ) ? self::fill_ids( $node['elements'], $used ) : [];
			}
			$out[] = $node;
		}
		return $out;
	}

	/* ───────────── 6. element-set-content ───────────── */

	/**
	 * 這個元素可以用 set-content 改的鍵（name => 控制項或屬性定義）；1.4.0 起也是可以綁動態標籤的範圍（YSElementorDynamic）。
	 *
	 * @param object|null $type 類型物件。
	 * @return array<string, array<string, mixed>>
	 */
	public static function content_keys( $type ): array {
		if ( YSElementorRules::is_atomic( $type ) ) {
			$out = [];
			foreach ( array_keys( (array) $type::get_props_schema() ) as $key ) {
				if ( ! in_array( $key, [ 'classes', 'attributes' ], true ) ) {
					$out[ (string) $key ] = [ 'type' => 'atomic' ];
				}
			}
			return $out;
		}
		$out = [];
		foreach ( YSElementorRules::controls( $type ) as $name => $control ) {
			$ctl_type = (string) ( $control['type'] ?? '' );
			if ( 'content' === ( $control['tab'] ?? 'content' ) && ! in_array( $ctl_type, YSElementorRules::UI_CONTROL_TYPES, true ) && ! in_array( $ctl_type, [ 'color', 'font', 'popover_toggle' ], true ) ) {
				$out[ (string) $name ] = $control;
			}
		}
		return $out;
	}

	/**
	 * 媒體控制項的值：一定要是媒體庫附件、綁定帳號讀得到；網址由伺服器補。
	 *
	 * @param mixed  $value 值。
	 * @param string $key   控制項名稱。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function media_value( $value, string $key ) {
		$id = is_array( $value ) && isset( $value['id'] ) && is_numeric( $value['id'] ) ? (int) $value['id'] : 0;
		if ( $id <= 0 || 'attachment' !== get_post_type( $id ) || ! current_user_can( 'read_post', $id ) ) {
			return new \WP_Error( 'bad_media', '「' . $key . '」要給媒體庫附件 { "id": 附件ID }（先用 core 的 media-list 找）；不收外部網址。' );
		}
		return [
			'id'     => $id,
			'url'    => (string) wp_get_attachment_url( $id ),
			'alt'    => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'source' => 'library',
		];
	}

	/**
	 * 連結控制項的值：只收 http(s)、mailto、tel、站內相對路徑、#錨點。
	 *
	 * @param mixed  $value 值。
	 * @param string $key   控制項名稱。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function url_value( $value, string $key ) {
		$url = is_array( $value ) && is_string( $value['url'] ?? null ) ? trim( $value['url'] ) : ( is_string( $value ) ? trim( $value ) : '' );
		if ( '' !== $url ) {
			$scheme = (string) wp_parse_url( $url, PHP_URL_SCHEME );
			if ( '' !== $scheme && ! in_array( strtolower( $scheme ), [ 'http', 'https', 'mailto', 'tel' ], true ) ) {
				return new \WP_Error( 'bad_url', '「' . $key . '」的網址只收 http(s)、mailto、tel、站內路徑或 #錨點。' );
			}
		}
		$clean = '' === $url ? '' : esc_url_raw( $url, [ 'http', 'https', 'mailto', 'tel' ] );
		if ( '' !== $url && '' === $clean ) {
			return new \WP_Error( 'bad_url', '「' . $key . '」的網址格式不對。' );
		}
		return [
			'url'         => $clean,
			'is_external' => is_array( $value ) && ! empty( $value['is_external'] ) ? 'on' : '',
			'nofollow'    => is_array( $value ) && ! empty( $value['nofollow'] ) ? 'on' : '',
		];
	}

	/**
	 * element-set-content。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function set_content( $input = null ) {
		$plan = self::plan_set_content( $input, true );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$doc      = $plan['doc'];
		$tree     = $doc['tree'];
		$node     = $plan['node'];
		$settings = $plan['new']['settings'];
		$warnings = $plan['warnings'];
		YSElementorTree::apply_at(
			$tree,
			$plan['path'],
			static function ( array &$target ) use ( $settings ) {
				$target['settings'] = $settings;
				return true;
			}
		);
		$expect = YSElementorDynamic::expect_all( [ $plan['new'] ], [] !== $plan['dynamic'] ? [ (string) $node['id'] => $plan['dynamic'] ] : [] );
		$saved  = YSElementorDocument::save( $doc['post'], $tree, $doc['raw'], [ (string) $node['id'] ] );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$bad = YSElementorDynamic::mismatches( $saved['tree'], $expect );
		if ( [] !== $bad ) {
			YSElementorDocument::restore( (int) $doc['post']->ID, $doc['raw'] );
			return new \WP_Error( 'verify_failed', '動態標籤存檔後讀回對不上（' . implode( '、', $bad ) . '；Elementor 或其他外掛在存檔時改掉了），已還原成改之前的版本。請重新 page-read 確認。' );
		}
		$fresh_path = YSElementorTree::resolve_one( $saved['tree'], (string) $node['id'] );
		$fresh      = is_array( $fresh_path ) ? (array) YSElementorTree::node_at( $saved['tree'], $fresh_path ) : [];
		foreach ( $plan['keys'] as $key ) {
			if ( wp_json_encode( $fresh['settings'][ $key ] ?? null ) !== wp_json_encode( $settings[ $key ] ) ) {
				$warnings[] = '「' . $key . '」存檔後的值跟送出的不完全一樣（WordPress 或 Elementor 調整過，例如過濾 HTML）；請用 element-get 確認。';
			}
		}
		$extra = [
			'element_id' => (string) $node['id'],
			'changed'    => $plan['keys'],
			'warnings'   => $warnings,
		];
		if ( [] !== $plan['dynamic'] ) {
			$extra['dynamic'] = $plan['dynamic'];
		}
		return YSElementorDocument::result( $doc['post'], $saved, $extra );
	}

	/**
	 * element-set-content 的核准前驗證（不看暫時的編輯器鎖）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_set_content( $input = null ) {
		$plan = self::plan_set_content( $input, false );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * element-set-content 的核准單預覽：每個設定改之前→改之後、每個動態標籤綁什麼或移除（唯讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_set_content( $input = null ) {
		$plan = self::plan_set_content( $input, false );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$post  = $plan['doc']['post'];
		$node  = $plan['node'];
		$old   = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : [];
		$short = static function ( $value ): string {
			$text = is_string( $value ) ? $value : (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			return mb_strlen( $text ) > 300 ? mb_substr( $text, 0, 300 ) . '…' : $text;
		};
		$rows = [
			[ 'label' => __( '頁面', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: ID 2: 標題 3: 狀態 */ __( '#%1$s「%2$s」（%3$s）', 'ys-mcp' ), $post->ID, get_the_title( $post ), $post->post_status ) ],
			[ 'label' => __( '元素', 'ys-mcp' ), 'value' => sprintf( __( '%1$s（%2$s）', 'ys-mcp' ), (string) $node['id'], (string) ( $node['widgetType'] ?? $node['elType'] ?? '' ) ) ],
		];
		foreach ( $plan['keys'] as $key ) {
			$rows[] = [
				'label' => $key,
				'value' => ( array_key_exists( $key, $old ) ? $short( $old[ $key ] ) : __( '（沒設定）', 'ys-mcp' ) ) . ' → ' . $short( $plan['new']['settings'][ $key ] ),
			];
		}
		$bound = YSElementorDynamic::describe( $old[ YSElementorDynamic::KEY ] ?? [] );
		foreach ( $plan['dynamic'] as $control => $one ) {
			$line   = YSElementorDynamic::preview_line( (string) $control, $one );
			$rows[] = [
				'label' => sprintf( /* translators: %s: 控制項 */ __( '動態：%s', 'ys-mcp' ), $control ),
				'value' => isset( $bound[ $control ]['tag'] ) ? sprintf( /* translators: 1: 原本的標籤 2: 這次的變更 */ __( '原本綁 %1$s；%2$s', 'ys-mcp' ), $bound[ $control ]['tag'], $line ) : $line,
			];
		}
		$warnings = $plan['warnings'];
		if ( 'publish' === $post->post_status ) {
			$warnings[] = __( '這頁已發佈，核准後前台立即生效（寫前會存修訂版，可還原）。', 'ys-mcp' );
		}
		$parts = [];
		if ( [] !== $plan['keys'] ) {
			$parts[] = sprintf( /* translators: %s: 數量 */ __( '改 %s 個設定', 'ys-mcp' ), count( $plan['keys'] ) );
		}
		if ( [] !== $plan['dynamic'] ) {
			$parts[] = sprintf( /* translators: %s: 數量 */ __( '動態標籤 %s 個', 'ys-mcp' ), count( $plan['dynamic'] ) );
		}
		return [
			'summary'  => sprintf( /* translators: 1: 頁面 ID 2: 元素 ID 3: 變更 */ __( '頁面 #%1$s 元素 %2$s：%3$s', 'ys-mcp' ), $post->ID, (string) $node['id'], implode( __( '、', 'ys-mcp' ), $parts ) ),
			'rows'     => $rows,
			'warnings' => $warnings,
		];
	}

	/**
	 * element-set-content 的檢查與要寫的元素（驗證、預覽、執行共用；只讀）。
	 *
	 * @param mixed $input       輸入。
	 * @param bool  $check_locks 是否檢查編輯器鎖（執行時才檢查）。
	 * @return array{doc: array<string, mixed>, path: int[], node: array<string, mixed>, new: array<string, mixed>, keys: string[], dynamic: array<string, mixed>, warnings: string[]}|\WP_Error
	 */
	private static function plan_set_content( $input, bool $check_locks ) {
		$doc = YSElementorDocument::prepare_write( $input, $check_locks );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}
		$tree = $doc['tree'];
		$path = YSElementorTree::resolve_one( $tree, self::id_arg( $input, 'element_id' ) );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$node    = (array) YSElementorTree::node_at( $tree, $path );
		$in      = is_array( $input ) && is_array( $input['settings'] ?? null ) ? $input['settings'] : [];
		$dynamic = is_array( $input ) && is_array( $input['dynamic'] ?? null ) ? $input['dynamic'] : [];
		if ( [] === $in && [] === $dynamic ) {
			return new \WP_Error( 'ys_mcp_nothing_to_update', 'settings 或 dynamic 至少要有一個欄位。' );
		}
		$type    = YSElementorRules::type_of( $node );
		$allowed = self::content_keys( $type );
		if ( [] === $allowed ) {
			return new \WP_Error( 'controls_unavailable', '讀不到這個元素的內容控制項（' . (string) ( $node['widgetType'] ?? $node['elType'] ?? '' ) . '），沒有存檔。' );
		}
		$settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : [];
		foreach ( $in as $key => $value ) {
			$key = (string) $key;
			if ( YSElementorDynamic::KEY === $key ) {
				return new \WP_Error( 'unknown_control', '「__dynamic__」不能直接寫。要綁動態標籤請用 dynamic 參數：{ "控制項": { "tag": 標籤名稱, "settings": { … } } }（可用的標籤用 elementor-dynamic-tags-list 查），移除給 null。' );
			}
			if ( in_array( $key, self::RESERVED_KEYS, true ) || ! isset( $allowed[ $key ] ) ) {
				return new \WP_Error( 'unknown_control', '「' . $key . '」不是這個元素內容分頁的控制項。可以改的：' . implode( '、', array_slice( array_keys( $allowed ), 0, 40 ) ) . '。樣式請用 element-set-style。' );
			}
			if ( array_key_exists( $key, $dynamic ) ) {
				return new \WP_Error( 'dynamic_conflict', '「' . $key . '」同時在 settings 與 dynamic：綁動態標籤時前台顯示標籤的值，固定值不會顯示。請只送其中一個。' );
			}
			$ctl_type = (string) ( $allowed[ $key ]['type'] ?? '' );
			if ( 'media' === $ctl_type ) {
				$value = self::media_value( $value, $key );
			} elseif ( 'gallery' === $ctl_type ) {
				$items = [];
				foreach ( (array) $value as $one ) {
					$one = self::media_value( $one, $key );
					if ( is_wp_error( $one ) ) {
						return $one;
					}
					$items[] = [
						'id'  => $one['id'],
						'url' => $one['url'],
					];
				}
				$value = $items;
			} elseif ( 'url' === $ctl_type ) {
				$value = self::url_value( $value, $key );
			}
			if ( is_wp_error( $value ) ) {
				return $value;
			}
			$settings[ $key ] = $value;
		}
		$new             = $node;
		$new['settings'] = $settings;
		// 寫死樣式的守門看套 dynamic 之前的元素：__dynamic__ 還是原本的值，原本就有的照指紋放行（規則不變）。
		$gate_node = $new;
		$summary   = [];
		if ( [] !== $dynamic ) {
			$done = YSElementorDynamic::apply( $new, $dynamic, $allowed );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			$new     = $done['node'];
			$summary = $done['summary'];
		}

		$errors = YSElementorRules::validate_nodes( [ $new ], self::kind_at( $tree, array_slice( $path, 0, -1 ) ), count( $path ) - 1, self::ids_except( $tree, $node ) );
		if ( [] !== $errors ) {
			return YSElementorRules::to_error( $errors );
		}
		$warnings = [];
		$gate     = self::literal_gate( [ $gate_node ], YSElementorRules::literal_fingerprints( $tree ), $warnings );
		if ( true !== $gate ) {
			return $gate;
		}
		$bound = is_array( $new['settings'][ YSElementorDynamic::KEY ] ?? null ) ? $new['settings'][ YSElementorDynamic::KEY ] : [];
		foreach ( array_keys( $in ) as $key ) {
			if ( isset( $bound[ (string) $key ] ) ) {
				$warnings[] = sprintf( /* translators: %1$s: 控制項 */ __( '「%1$s」綁著動態標籤，前台顯示的是標籤的值；剛改的固定值要拿掉動態標籤（dynamic: { "%1$s": null }）才看得到。', 'ys-mcp' ), $key );
			}
		}
		return [
			'doc'      => $doc,
			'path'     => $path,
			'node'     => $node,
			'new'      => $new,
			'keys'     => array_map( 'strval', array_keys( $in ) ),
			'dynamic'  => $summary,
			'warnings' => $warnings,
		];
	}

	/* ───────────── 7. element-set-style ───────────── */

	/**
	 * element-set-style。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function set_style( $input = null ) {
		$doc = YSElementorDocument::prepare_write( $input );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}
		$tree = $doc['tree'];
		$path = YSElementorTree::resolve_one( $tree, self::id_arg( $input, 'element_id' ) );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$node = (array) YSElementorTree::node_at( $tree, $path );
		$type = YSElementorRules::type_of( $node );
		if ( YSElementorRules::is_atomic( $type ) ) {
			return new \WP_Error( 'atomic_style_unsupported', '這是 Elementor 4 原子元件，樣式存在 styles／classes，v0.1 不提供用這個工具改；請使用者在 Elementor 編輯器調整。' );
		}
		$controls = YSElementorRules::controls( $type );
		if ( [] === $controls ) {
			return new \WP_Error( 'controls_unavailable', '讀不到這個元素的控制項，沒有存檔。' );
		}
		$device = YSElementorArgs::str( $input, 'device', 'desktop' );
		if ( ! isset( self::DEVICES[ $device ] ) ) {
			return new \WP_Error( 'bad_device', 'device 只能是 desktop、tablet、mobile。' );
		}
		$suffix     = self::DEVICES[ $device ];
		$colors     = is_array( $input ) && is_array( $input['colors'] ?? null ) ? $input['colors'] : [];
		$typography = is_array( $input ) && is_array( $input['typography'] ?? null ) ? $input['typography'] : [];
		$spacing    = is_array( $input ) && is_array( $input['spacing'] ?? null ) ? $input['spacing'] : [];
		if ( [] === $colors && [] === $typography && [] === $spacing ) {
			return new \WP_Error( 'ys_mcp_nothing_to_update', 'colors、typography、spacing 至少給一個。' );
		}
		$literal_ok = YSElementorArgs::bool( $input, 'allow_literal' ) && YSElementorRules::literal_allowed();
		$kit_colors = YSElementorKit::color_ids();
		$kit_types  = YSElementorKit::typography_ids();
		$settings   = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : [];
		$globals    = isset( $settings['__globals__'] ) && is_array( $settings['__globals__'] ) ? $settings['__globals__'] : [];
		$changes    = [];
		$warnings   = [];
		$color_ctls = static fn(): array => array_keys( array_filter( $controls, static fn( $c ): bool => 'color' === ( $c['type'] ?? '' ) && isset( $c['global'] ) ) );

		foreach ( $colors as $control => $value ) {
			$name = (string) $control . $suffix;
			$ctl  = self::device_control( $controls, (string) $control, $suffix );
			if ( ! is_array( $ctl ) || 'color' !== ( $ctl['type'] ?? '' ) ) {
				return new \WP_Error( 'unknown_control', '「' . $name . '」不是這個元素的顏色控制項。可用的：' . implode( '、', array_slice( $color_ctls(), 0, 30 ) ) . '。' );
			}
			$value = is_scalar( $value ) ? trim( (string) $value ) : '';
			if ( in_array( $value, $kit_colors, true ) ) {
				if ( ! isset( $ctl['global'] ) ) {
					return new \WP_Error( 'control_no_global', '「' . $name . '」不支援 Kit 全站色。' );
				}
				$globals[ $name ] = YSElementorRules::global_ref( 'colors', $value );
				unset( $settings[ $name ] );
				$changes[] = $name . ' → Kit 色 ' . $value;
			} elseif ( YSElementorRules::is_literal_color( $value ) ) {
				if ( ! $literal_ok ) {
					return new \WP_Error( 'literal_color_rejected', '不收寫死的色碼（' . $value . '）。請用 Kit 色 id：' . implode( '、', $kit_colors ) . '。需要新顏色請使用者到 Elementor「網站設定 → 全站顏色」新增。' );
				}
				$settings[ $name ] = $value;
				unset( $globals[ $name ] );
				$warnings[] = '「' . $name . '」照管理員設定寫死色碼 ' . $value . '，之後改 Kit 不會跟著變。';
				$changes[]  = $name . ' → ' . $value;
			} else {
				return new \WP_Error( 'unknown_kit_color', 'Kit 沒有顏色「' . $value . '」。可用的：' . implode( '、', $kit_colors ) . '（kit-get 查名稱）。' );
			}
		}

		foreach ( $typography as $prefix => $value ) {
			$prefix = rtrim( (string) $prefix, '_' );
			$toggle = $prefix . '_typography';
			$ctl    = $controls[ $toggle ] ?? null;
			if ( ! is_array( $ctl ) || 'typography' !== ( $ctl['groupType'] ?? '' ) || 'popover_toggle' !== ( $ctl['type'] ?? '' ) ) {
				$groups = array_keys( array_filter( $controls, static fn( $c ): bool => 'popover_toggle' === ( $c['type'] ?? '' ) && 'typography' === ( $c['groupType'] ?? '' ) ) );
				return new \WP_Error( 'unknown_control', '「' . $prefix . '」不是這個元素的字型群組。可用的群組前綴：' . implode( '、', array_map( static fn( $g ): string => substr( (string) $g, 0, -11 ), $groups ) ) . '。' );
			}
			$value = is_scalar( $value ) ? trim( (string) $value ) : '';
			if ( ! in_array( $value, $kit_types, true ) ) {
				return new \WP_Error( 'unknown_kit_typography', 'Kit 沒有字型「' . $value . '」（字型只收 Kit 的 id）。可用的：' . implode( '、', $kit_types ) . '。' );
			}
			if ( ! isset( $ctl['global'] ) ) {
				return new \WP_Error( 'control_no_global', '「' . $prefix . '」字型群組不支援 Kit 全站字型。' );
			}
			if ( '' !== $suffix ) {
				$warnings[] = 'Kit 字型套用到所有裝置（字型群組的全站設定不分裝置）。';
			}
			$globals[ $toggle ] = YSElementorRules::global_ref( 'typography', $value );
			$group = [];
			foreach ( $controls as $name => $c ) {
				if ( ( $c['groupPrefix'] ?? '' ) === $prefix . '_' && ( $c['groupType'] ?? '' ) === 'typography' ) {
					$group[ (string) $name ] = true;
				}
			}
			// 本地字型設定（含裝置版本 typography_font_size_tablet 這種沒有獨立控制項的鍵）一起拿掉，才不會蓋過 Kit 字型。
			$removed = [];
			foreach ( array_keys( $settings ) as $key ) {
				$base = (string) preg_replace( '/_(tablet|mobile|tablet_extra|mobile_extra|laptop|widescreen)$/', '', (string) $key );
				if ( isset( $group[ (string) $key ] ) || isset( $group[ $base ] ) ) {
					unset( $settings[ $key ] );
					$removed[] = (string) $key;
				}
			}
			unset( $globals[ $prefix . '_font_family' ] );
			$changes[] = $toggle . ' → Kit 字型 ' . $value . ( [] !== $removed ? '（拿掉本地字型設定：' . implode( '、', $removed ) . '）' : '' );
		}

		foreach ( $spacing as $control => $value ) {
			$name = (string) $control . $suffix;
			$ctl  = self::device_control( $controls, (string) $control, $suffix );
			if ( ! is_array( $ctl ) || 'dimensions' !== ( $ctl['type'] ?? '' ) ) {
				$dims = [];
				foreach ( $controls as $ctl_name => $c ) {
					$ctl_name = (string) $ctl_name;
					if ( 'dimensions' === ( $c['type'] ?? '' ) && 1 !== preg_match( '/_(tablet|mobile|mobile_extra|tablet_extra|laptop|widescreen)$/', $ctl_name ) ) {
						$dims[] = $ctl_name;
					}
				}
				return new \WP_Error( 'unknown_control', '「' . $name . '」不是這個元素的間距控制項（裝置版本會自動加 _tablet／_mobile，key 只寫基本名稱）。可用的：' . implode( '、', array_slice( $dims, 0, 30 ) ) . '。' );
			}
			if ( ! is_array( $value ) ) {
				return new \WP_Error( 'bad_spacing', '「' . $name . '」要是 { unit, top, right, bottom, left, isLinked }。' );
			}
			$unit  = is_string( $value['unit'] ?? null ) ? $value['unit'] : 'px';
			$units = isset( $ctl['size_units'] ) && is_array( $ctl['size_units'] ) ? $ctl['size_units'] : self::SPACING_UNITS;
			if ( ! in_array( $unit, self::SPACING_UNITS, true ) || ! in_array( $unit, $units, true ) ) {
				return new \WP_Error( 'bad_spacing', '「' . $name . '」的單位只能是：' . implode( '、', array_values( array_intersect( self::SPACING_UNITS, $units ) ) ) . '。' );
			}
			$dims = [ 'unit' => $unit ];
			foreach ( [ 'top', 'right', 'bottom', 'left' ] as $side ) {
				$side_value = $value[ $side ] ?? '';
				if ( '' !== $side_value && ! ( is_numeric( $side_value ) && abs( (float) $side_value ) <= 10000 ) ) {
					return new \WP_Error( 'bad_spacing', '「' . $name . '」的 ' . $side . ' 要是數字（或空字串＝不設）。' );
				}
				$dims[ $side ] = '' === $side_value ? '' : (string) ( 0 + $side_value );
			}
			$dims['isLinked']  = ! empty( $value['isLinked'] );
			$settings[ $name ] = $dims;
			$changes[]         = $name . ' → ' . implode( ' ', [ $dims['top'], $dims['right'], $dims['bottom'], $dims['left'] ] ) . ' ' . $unit;
		}

		if ( [] !== $globals ) {
			$settings['__globals__'] = $globals;
		} else {
			unset( $settings['__globals__'] );
		}
		$new             = $node;
		$new['settings'] = $settings;
		$errors          = YSElementorRules::validate_nodes( [ $new ], self::kind_at( $tree, array_slice( $path, 0, -1 ) ), count( $path ) - 1, self::ids_except( $tree, $node ) );
		if ( [] !== $errors ) {
			return YSElementorRules::to_error( $errors );
		}
		// 1.4.0 補審 E：一律過守門（以前允許寫死樣式時整個跳過，短代碼、資料來源設定也一起放行）；
		// 寫死的顏色在上面已經照管理員設定處理、寫過警告，守門轉成的同一句警告不重複列（$told）。
		$gate = self::literal_gate( [ $new ], YSElementorRules::literal_fingerprints( $tree ), $warnings, $literal_ok );
		if ( true !== $gate ) {
			return $gate;
		}
		YSElementorTree::apply_at(
			$tree,
			$path,
			static function ( array &$target ) use ( $settings ) {
				$target['settings'] = $settings;
				return true;
			}
		);
		$saved = YSElementorDocument::save( $doc['post'], $tree, $doc['raw'], [ (string) $node['id'] ] );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$fresh_path = YSElementorTree::resolve_one( $saved['tree'], (string) $node['id'] );
		$fresh      = is_array( $fresh_path ) ? (array) YSElementorTree::node_at( $saved['tree'], $fresh_path ) : [];
		foreach ( $globals as $key => $ref ) {
			if ( ( $fresh['settings']['__globals__'][ $key ] ?? null ) !== $ref ) {
				YSElementorDocument::restore( (int) $doc['post']->ID, $doc['raw'] );
				return new \WP_Error( 'verify_failed', '「' . $key . '」的 Kit 參照存檔後讀回不一致，已還原成改之前的版本。' );
			}
		}
		return YSElementorDocument::result(
			$doc['post'],
			$saved,
			[
				'element_id' => (string) $node['id'],
				'device'     => $device,
				'changes'    => $changes,
				'warnings'   => $warnings,
			]
		);
	}

	/* ───────────── 8. element-insert ───────────── */

	/**
	 * element-insert。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function insert( $input = null ) {
		$doc = YSElementorDocument::prepare_write( $input );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}
		$tree        = $doc['tree'];
		$parent_id   = self::id_arg( $input, 'parent_id' );
		$parent_path = [];
		if ( '' !== $parent_id ) {
			$parent_path = YSElementorTree::resolve_one( $tree, $parent_id );
			if ( is_wp_error( $parent_path ) ) {
				return $parent_path;
			}
		}
		$element = is_array( $input ) && is_array( $input['element'] ?? null ) ? $input['element'] : null;
		if ( null === $element || [] === $element ) {
			return new \WP_Error( 'ys_mcp_bad_element', 'element 要是一個元素物件：{ elType, widgetType?, settings, elements }（id 由伺服器產生）。' );
		}
		$existing = YSElementorTree::collect_ids( $tree );
		$used     = $existing;
		$element  = YSElementorTree::regen_ids( $element, $used ); // 不信任 AI 給的 ID。
		$count    = YSElementorTree::count_nodes( [ $element ] );
		if ( $count > self::MAX_INSERT_NODES ) {
			return new \WP_Error( 'too_many_elements', '一次最多插入 ' . self::MAX_INSERT_NODES . ' 個元素（這次 ' . $count . ' 個），請分批。' );
		}
		// 1.4.0：元素上的 dynamic 鍵展開成 settings.__dynamic__（伺服器組字串）；寫死樣式的守門看展開前的（AI 直接寫的 __dynamic__ 照舊拒收）。
		$gate_src = $element;
		$expanded = YSElementorDynamic::expand( [ $element ] );
		if ( is_wp_error( $expanded ) ) {
			return $expanded;
		}
		$element = (array) $expanded['nodes'][0];
		$errors  = YSElementorRules::validate_nodes( [ $element ], self::kind_at( $tree, $parent_path ), count( $parent_path ), $existing );
		if ( [] !== $errors ) {
			return YSElementorRules::to_error( $errors );
		}
		$warnings = [];
		$gate     = self::literal_gate( [ $gate_src ], [], $warnings );
		if ( true !== $gate ) {
			return $gate;
		}
		$children = [] === $parent_path ? $tree : (array) ( YSElementorTree::node_at( $tree, $parent_path )['elements'] ?? [] );
		$position = is_array( $input ) && isset( $input['position'] ) && is_numeric( $input['position'] ) ? (int) $input['position'] : count( $children );
		$ok       = YSElementorTree::insert_at( $tree, $parent_path, $position, $element );
		if ( true !== $ok ) {
			return $ok;
		}
		$expect  = YSElementorDynamic::expect_all( [ $element ], $expanded['summary'] );
		$new_ids = array_keys( YSElementorTree::collect_ids( [ $element ] ) );
		$saved   = YSElementorDocument::save( $doc['post'], $tree, $doc['raw'], $new_ids );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$bad = YSElementorDynamic::mismatches( $saved['tree'], $expect );
		if ( [] !== $bad ) {
			YSElementorDocument::restore( (int) $doc['post']->ID, $doc['raw'] );
			return new \WP_Error( 'verify_failed', '動態標籤存檔後讀回對不上（' . implode( '、', $bad ) . '），已還原成改之前的版本。請重新 page-read 確認。' );
		}
		$extra = [
			'element_id' => (string) $element['id'],
			'new_ids'    => $new_ids,
			'parent_id'  => '' !== $parent_id ? $parent_id : null,
			'position'   => max( 0, min( $position, count( $children ) ) ),
			'warnings'   => $warnings,
		];
		if ( [] !== $expanded['summary'] ) {
			$extra['dynamic'] = $expanded['summary'];
		}
		return YSElementorDocument::result( $doc['post'], $saved, $extra );
	}

	/* ───────────── 9. element-move ───────────── */

	/**
	 * element-move（同一頁內）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function move( $input = null ) {
		$doc = YSElementorDocument::prepare_write( $input );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}
		$tree       = $doc['tree'];
		$element_id = self::id_arg( $input, 'element_id' );
		$path       = YSElementorTree::resolve_one( $tree, $element_id );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$to_id     = self::id_arg( $input, 'to_parent_id' );
		$to_path   = [];
		if ( '' !== $to_id ) {
			$to_path = YSElementorTree::resolve_one( $tree, $to_id );
			if ( is_wp_error( $to_path ) ) {
				return $to_path;
			}
			if ( $to_path === $path || YSElementorTree::is_ancestor_path( $path, $to_path ) ) {
				return new \WP_Error( 'move_into_self', '不能把元素搬進它自己或它的子元素裡。' );
			}
		}
		$node = (array) YSElementorTree::node_at( $tree, $path );
		$why  = YSElementorRules::parent_problem( self::kind_at( $tree, $to_path ), (string) ( $node['elType'] ?? '' ), YSElementorRules::type_of( $node ) );
		if ( null !== $why ) {
			return new \WP_Error( '' === $to_id ? 'widget_at_root' : 'bad_parent', '不能搬到那裡：' . $why );
		}
		if ( count( $to_path ) + YSElementorTree::max_depth( [ $node ] ) > YSElementorRules::MAX_DEPTH ) {
			return new \WP_Error( 'too_deep', '搬過去後巢狀會超過 ' . YSElementorRules::MAX_DEPTH . ' 層。' );
		}
		$removed = YSElementorTree::remove_at( $tree, $path );
		if ( null === $removed ) {
			return new \WP_Error( 'invalid_path', '內部錯誤：拿不出元素。' );
		}
		if ( '' !== $to_id ) {
			$to_path = YSElementorTree::resolve_one( $tree, $to_id ); // 拿掉之後索引可能位移，重找。
			if ( is_wp_error( $to_path ) ) {
				return $to_path;
			}
		}
		$children = [] === $to_path ? $tree : (array) ( YSElementorTree::node_at( $tree, $to_path )['elements'] ?? [] );
		$position = is_array( $input ) && isset( $input['position'] ) && is_numeric( $input['position'] ) ? (int) $input['position'] : count( $children );
		$ok       = YSElementorTree::insert_at( $tree, $to_path, $position, $removed );
		if ( true !== $ok ) {
			return $ok;
		}
		$saved = YSElementorDocument::save( $doc['post'], $tree, $doc['raw'], [ $element_id ] );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$fresh = YSElementorTree::resolve_one( $saved['tree'], $element_id );
		$warn  = [];
		if ( is_array( $fresh ) ) {
			$parent_now = count( $fresh ) > 1 ? (string) ( YSElementorTree::node_at( $saved['tree'], array_slice( $fresh, 0, -1 ) )['id'] ?? '' ) : '';
			if ( $parent_now !== $to_id ) {
				$warn[] = '讀回時元素的上層是「' . $parent_now . '」，不是「' . $to_id . '」；請 page-read 確認。';
			}
		}
		return YSElementorDocument::result(
			$doc['post'],
			$saved,
			[
				'element_id'   => $element_id,
				'to_parent_id' => '' !== $to_id ? $to_id : null,
				'position'     => max( 0, min( $position, count( $children ) ) ),
				'warnings'     => $warn,
			]
		);
	}

	/* ───────────── 10. element-duplicate ───────────── */

	/**
	 * element-duplicate：深拷貝、重給 ID、放在原元素後面。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function duplicate( $input = null ) {
		$doc = YSElementorDocument::prepare_write( $input );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}
		$tree = $doc['tree'];
		$path = YSElementorTree::resolve_one( $tree, self::id_arg( $input, 'element_id' ) );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$node  = (array) YSElementorTree::node_at( $tree, $path );
		$used  = YSElementorTree::collect_ids( $tree );
		$copy  = YSElementorTree::regen_ids( $node, $used );
		$count = YSElementorTree::count_nodes( [ $copy ] );
		if ( $count > self::MAX_INSERT_NODES ) {
			return new \WP_Error( 'too_many_elements', '這個元素含 ' . $count . ' 個子元素，超過一次複製的上限 ' . self::MAX_INSERT_NODES . '。' );
		}
		// 1.4.0 補審 E：複製出來的元素也過守門。複本是同一頁原有元素一字不改的拷貝（只換 ID），算頁面上原本就有的：
		// 短代碼指紋綁元素 ID，複本的換成新 ID 後一併放行（照收並警告）；寫死的樣式、資料來源設定的指紋不看 ID，本來就放行。
		$warnings = [];
		$allowed  = YSElementorRules::literal_fingerprints( $tree );
		foreach ( YSElementorRules::literal_fingerprints( [ $copy ] ) as $fp => $where ) {
			if ( 0 === strpos( (string) $fp, YSElementorRules::SHORTCODE_FP ) ) {
				$allowed[ $fp ] = $where;
			}
		}
		$gate = self::literal_gate( [ $copy ], $allowed, $warnings );
		if ( true !== $gate ) {
			return $gate;
		}
		$ok = YSElementorTree::insert_at( $tree, array_slice( $path, 0, -1 ), (int) end( $path ) + 1, $copy );
		if ( true !== $ok ) {
			return $ok;
		}
		$new_ids = array_keys( YSElementorTree::collect_ids( [ $copy ] ) );
		$saved   = YSElementorDocument::save( $doc['post'], $tree, $doc['raw'], $new_ids );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return YSElementorDocument::result(
			$doc['post'],
			$saved,
			[
				'element_id' => (string) $node['id'],
				'copy_id'    => (string) $copy['id'],
				'new_ids'    => $new_ids,
			] + ( [] !== $warnings ? [ 'warnings' => $warnings ] : [] )
		);
	}

	/* ───────────── 11. element-delete ───────────── */

	/**
	 * element-delete（破壞性）：寫前存修訂版，回傳被刪的元素數與文字摘要。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete( $input = null ) {
		$plan = self::plan_delete( $input, true );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$doc        = $plan['doc'];
		$tree       = $plan['tree'];
		$element_id = $plan['element_id'];
		$removed    = $plan['removed'];
		$texts      = $plan['texts'];
		$saved      = YSElementorDocument::save( $doc['post'], $tree, $doc['raw'], [] );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		if ( [] !== YSElementorTree::locate( $saved['tree'], $element_id ) ) {
			YSElementorDocument::restore( (int) $doc['post']->ID, $doc['raw'] );
			return new \WP_Error( 'verify_failed', '存檔後元素還在，已還原。' );
		}
		return YSElementorDocument::result(
			$doc['post'],
			$saved,
			[
				'deleted_id'       => $element_id,
				'deleted_elements' => YSElementorTree::count_nodes( [ $removed ] ),
				'deleted_texts'    => $texts,
				'undo'             => '可在後台這頁的「修訂版本」還原到 revision_before。',
			]
		);
	}

	/**
	 * element-delete 的核准前驗證：頁面與樂觀鎖、元素存在（不看暫時的編輯器鎖，執行時再檢查）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_delete( $input = null ) {
		$plan = self::plan_delete( $input, false );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * element-delete 的核准單預覽：被刪的元素類型、連同子元素共幾個、各類型數量、文字摘要（唯讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_delete( $input = null ) {
		$plan = self::plan_delete( $input, false );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$removed = $plan['removed'];
		$count   = YSElementorTree::count_nodes( [ $removed ] );
		$post    = $plan['doc']['post'];
		$rows    = [
			[ 'label' => __( '頁面', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: ID 2: 標題 3: 狀態 */ __( '#%1$s「%2$s」（%3$s）', 'ys-mcp' ), $post->ID, get_the_title( $post ), $post->post_status ) ],
			[ 'label' => __( '刪除的元素', 'ys-mcp' ), 'value' => sprintf( __( '%1$s（%2$s）', 'ys-mcp' ), $plan['element_id'], self::node_kind( $removed ) ), 'tone' => 'danger' ],
			[ 'label' => __( '連同子元素共', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 數量 */ __( '%s 個', 'ys-mcp' ), $count ), 'tone' => $count > 1 ? 'warning' : 'normal' ],
			[ 'label' => __( '各類型數量', 'ys-mcp' ), 'value' => self::kind_counts( [ $removed ] ) ],
		];
		if ( [] !== $plan['texts'] ) {
			$rows[] = [ 'label' => __( '會消失的文字', 'ys-mcp' ), 'value' => implode( "\n", $plan['texts'] ) ];
		}
		return [
			'summary'  => sprintf( /* translators: 1: 頁面 ID 2: 元素 ID 3: 類型 4: 數量 */ __( '頁面 #%1$s：刪除元素 %2$s（%3$s）與 %4$s 個子元素', 'ys-mcp' ), $post->ID, $plan['element_id'], self::node_kind( $removed ), max( 0, $count - 1 ) ),
			'rows'     => $rows,
			'warnings' => 'publish' === $post->post_status ? [ __( '這頁已發佈，核准後前台立即生效（可從修訂版本還原）。', 'ys-mcp' ) ] : [],
		];
	}

	/**
	 * element-delete 的檢查與刪除後的樹（驗證、預覽、執行共用；只讀）。
	 *
	 * @param mixed $input       輸入。
	 * @param bool  $check_locks 是否檢查編輯器鎖（執行時才檢查）。
	 * @return array{doc: array<string, mixed>, tree: array<int, mixed>, element_id: string, removed: array<string, mixed>, texts: string[]}|\WP_Error
	 */
	private static function plan_delete( $input, bool $check_locks ) {
		$doc = YSElementorDocument::prepare_write( $input, $check_locks );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}
		$tree       = $doc['tree'];
		$element_id = self::id_arg( $input, 'element_id' );
		$path       = YSElementorTree::resolve_one( $tree, $element_id );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$removed = YSElementorTree::remove_at( $tree, $path );
		if ( null === $removed ) {
			return new \WP_Error( 'invalid_path', '內部錯誤：拿不出元素。' );
		}
		$texts = [];
		YSElementorTree::walk(
			[ $removed ],
			static function ( array $node ) use ( &$texts ): void {
				$text = YSElementorTree::text_of( $node, 60 );
				if ( '' !== $text && count( $texts ) < 10 ) {
					$texts[] = $text;
				}
			}
		);
		return [
			'doc'        => $doc,
			'tree'       => $tree,
			'element_id' => $element_id,
			'removed'    => $removed,
			'texts'      => $texts,
		];
	}

	/**
	 * 元素類型的顯示名（widget 用 widgetType，其他用 elType）。
	 *
	 * @param array<string, mixed> $node 元素。
	 */
	private static function node_kind( array $node ): string {
		$el = (string) ( $node['elType'] ?? '' );
		return 'widget' === $el && '' !== (string) ( $node['widgetType'] ?? '' ) ? (string) $node['widgetType'] : ( '' !== $el ? $el : '?' );
	}

	/**
	 * 各類型的數量（多到少，最多 15 種）。
	 *
	 * @param array<int, mixed> $nodes 元素清單。
	 */
	private static function kind_counts( array $nodes ): string {
		$counts = [];
		YSElementorTree::walk(
			$nodes,
			static function ( array $node ) use ( &$counts ): void {
				$kind            = self::node_kind( $node );
				$counts[ $kind ] = ( $counts[ $kind ] ?? 0 ) + 1;
			}
		);
		arsort( $counts );
		$out = [];
		foreach ( array_slice( $counts, 0, 15, true ) as $kind => $n ) {
			$out[] = $kind . ' × ' . $n;
		}
		return [] !== $out ? implode( __( '、', 'ys-mcp' ), $out ) : __( '（無）', 'ys-mcp' );
	}

	/* ───────────── 12. page-write ───────────── */

	/**
	 * page-write（破壞性）：整頁元素樹替換。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function page_write( $input = null ) {
		$plan = self::plan_page_write( $input, true );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$doc      = $plan['doc'];
		$elements = $plan['elements'];
		$old      = $plan['old'];
		$warnings = $plan['warnings'];
		$expect   = YSElementorDynamic::expect_all( $elements, $plan['dynamic'] );
		$saved    = YSElementorDocument::save( $doc['post'], $elements, $doc['raw'], array_keys( YSElementorTree::collect_ids( $elements ) ) );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$bad = YSElementorDynamic::mismatches( $saved['tree'], $expect );
		if ( [] !== $bad ) {
			YSElementorDocument::restore( (int) $doc['post']->ID, $doc['raw'] );
			return new \WP_Error( 'verify_failed', '動態標籤存檔後讀回對不上（' . implode( '、', $bad ) . '），已還原成改之前的版本。請重新 page-read 確認。' );
		}
		$extra = [
			'elements_before' => $old,
			'elements_after'  => YSElementorTree::count_nodes( $saved['tree'] ),
			'warnings'        => $warnings,
		];
		if ( [] !== $plan['dynamic'] ) {
			$extra['dynamic'] = $plan['dynamic'];
		}
		return YSElementorDocument::result( $doc['post'], $saved, $extra );
	}

	/**
	 * page-write 的核准前驗證：頁面與樂觀鎖、元素數上限、縮減保護、元素規則、寫死樣式（不看暫時的編輯器鎖）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_page_write( $input = null ) {
		$plan = self::plan_page_write( $input, false );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * page-write 的核准單預覽：元素數改之前與改之後、各類型數量、保留與新的元素 ID 數、會消失的元素（唯讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_page_write( $input = null ) {
		$plan = self::plan_page_write( $input, false );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$post     = $plan['doc']['post'];
		$old_ids  = YSElementorTree::collect_ids( $plan['doc']['tree'] );
		$new_ids  = YSElementorTree::collect_ids( $plan['elements'] );
		$kept     = count( array_intersect_key( $old_ids, $new_ids ) );
		$gone     = count( array_diff_key( $old_ids, $new_ids ) );
		$rows     = [
			[ 'label' => __( '頁面', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: ID 2: 標題 3: 狀態 */ __( '#%1$s「%2$s」（%3$s）', 'ys-mcp' ), $post->ID, get_the_title( $post ), $post->post_status ) ],
			[ 'label' => __( '元素數', 'ys-mcp' ), 'value' => $plan['old'] . ' → ' . $plan['new'], 'tone' => $plan['new'] * 2 < $plan['old'] ? 'danger' : 'warning' ],
			[ 'label' => __( '保留原本的元素', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 數量 */ __( '%s 個（沿用原 id）', 'ys-mcp' ), $kept ) ],
			[ 'label' => __( '原本有、新樹沒有', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 數量 */ __( '%s 個', 'ys-mcp' ), $gone ), 'tone' => $gone > 0 ? 'warning' : 'normal' ],
			[ 'label' => __( '改之前的類型', 'ys-mcp' ), 'value' => self::kind_counts( $plan['doc']['tree'] ) ],
			[ 'label' => __( '改之後的類型', 'ys-mcp' ), 'value' => self::kind_counts( $plan['elements'] ) ],
		];
		$lines = [];
		foreach ( $plan['dynamic'] as $element_id => $controls ) {
			foreach ( (array) $controls as $control => $one ) {
				$lines[] = $element_id . '.' . YSElementorDynamic::preview_line( (string) $control, $one );
			}
		}
		if ( [] !== $lines ) {
			$rows[] = [ 'label' => __( '動態標籤', 'ys-mcp' ), 'value' => implode( "\n", array_slice( $lines, 0, 40 ) ) . ( count( $lines ) > 40 ? "\n" . sprintf( /* translators: %s: 數量 */ __( '…共 %s 個', 'ys-mcp' ), count( $lines ) ) : '' ) ];
		}
		$warnings = $plan['warnings'];
		if ( $plan['new'] * 2 < $plan['old'] ) {
			$warnings[] = __( '新的樹比原本少一半以上（allow_shrink=true）：大部分內容會被換掉。', 'ys-mcp' );
		}
		if ( 'publish' === $post->post_status ) {
			$warnings[] = __( '這頁已發佈，核准後前台立即生效（寫前會存修訂版，可還原）。', 'ys-mcp' );
		}
		return [
			'summary'  => $gone > 0 ? sprintf( /* translators: 1: 頁面 ID 2: 原本的數量 3: 之後的數量 4: 消失的數量 */ __( '頁面 #%1$s 整頁替換：元素 %2$s → %3$s，%4$s 個原有元素會消失', 'ys-mcp' ), $post->ID, $plan['old'], $plan['new'], $gone ) : sprintf( /* translators: 1: 頁面 ID 2: 原本的數量 3: 之後的數量 */ __( '頁面 #%1$s 整頁替換：元素 %2$s → %3$s', 'ys-mcp' ), $post->ID, $plan['old'], $plan['new'] ),
			'rows'     => $rows,
			'warnings' => $warnings,
		];
	}

	/**
	 * page-write 的檢查與要寫的樹（驗證、預覽、執行共用；只讀）。
	 *
	 * @param mixed $input       輸入。
	 * @param bool  $check_locks 是否檢查編輯器鎖（執行時才檢查）。
	 * @return array{doc: array<string, mixed>, elements: array<int, mixed>, old: int, new: int, warnings: string[], dynamic: array<string, mixed>}|\WP_Error
	 */
	private static function plan_page_write( $input, bool $check_locks ) {
		$doc = YSElementorDocument::prepare_write( $input, $check_locks );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}
		$elements = is_array( $input ) && is_array( $input['elements'] ?? null ) ? array_values( $input['elements'] ) : null;
		if ( null === $elements ) {
			return new \WP_Error( 'ys_mcp_bad_elements', 'elements 要是頂層元素陣列（完整的樹）。' );
		}
		$used     = [];
		$elements = self::fill_ids( $elements, $used );
		$new      = YSElementorTree::count_nodes( $elements );
		$old      = YSElementorTree::count_nodes( $doc['tree'] );
		if ( $new > self::MAX_PAGE_NODES ) {
			return new \WP_Error( 'too_many_elements', '整頁最多 ' . self::MAX_PAGE_NODES . ' 個元素（這次 ' . $new . ' 個）。' );
		}
		if ( $old >= 4 && $new * 2 < $old && ! YSElementorArgs::bool( $input, 'allow_shrink' ) ) {
			return new \WP_Error( 'shrink_rejected', '新的樹只有 ' . $new . ' 個元素，原本有 ' . $old . ' 個（少了一半以上）。如果真的要大幅刪減，請跟使用者確認後加 allow_shrink=true。' );
		}
		// 1.4.0：元素上的 dynamic 鍵展開成 settings.__dynamic__；寫死樣式的守門看展開前的（原本就有的 __dynamic__ 照指紋保留）。
		$gate_src = $elements;
		$expanded = YSElementorDynamic::expand( $elements );
		if ( is_wp_error( $expanded ) ) {
			return $expanded;
		}
		$elements = $expanded['nodes'];
		$errors   = YSElementorRules::validate_nodes( $elements, null, 0, [] );
		if ( [] !== $errors ) {
			return YSElementorRules::to_error( $errors );
		}
		$warnings = [];
		$gate     = self::literal_gate( $gate_src, YSElementorRules::literal_fingerprints( $doc['tree'] ), $warnings );
		if ( true !== $gate ) {
			return $gate;
		}
		return [
			'doc'      => $doc,
			'elements' => $elements,
			'old'      => $old,
			'new'      => $new,
			'warnings' => $warnings,
			'dynamic'  => $expanded['summary'],
		];
	}
}
