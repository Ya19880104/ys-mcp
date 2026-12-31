<?php
/**
 * core：媒體（讀一筆、上傳、從網址下載、改文字欄位、永久刪除；v0.2）
 *
 * 上傳與下載的安全檢查在 YSMediaUploader；SVG 淨化在 YSSvgSanitizer。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSMediaWriteTools {

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$media_id = [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '媒體 ID（media-list）。',
		];
		$fields   = [
			'title'       => [ 'type' => 'string', 'maxLength' => 300, 'description' => '標題（沒給＝檔名）。' ],
			'alt'         => [ 'type' => 'string', 'maxLength' => 500, 'description' => '替代文字（圖片建議一定要給）。' ],
			'caption'     => [ 'type' => 'string', 'maxLength' => 2000, 'description' => '說明（caption）。' ],
			'description' => [ 'type' => 'string', 'maxLength' => 10000, 'description' => '描述。' ],
			'post_id'     => [ 'type' => 'integer', 'minimum' => 0, 'description' => '附加到哪篇內容（選填，要能編輯它）。' ],
		];
		return [
			'media-get'      => [
				'label'        => '讀取媒體',
				'description'  => '讀一個媒體檔：檔名、類型、大小、尺寸、網址、各尺寸縮圖、alt、標題、說明、描述、附加到哪篇、被幾篇當精選圖片。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'upload_files',
				'category'     => 'ys-mcp-core-media',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'media_id' => $media_id ],
					'required'             => [ 'media_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'get' ],
				'permission'   => [ self::class, 'can_read' ],
			],
			'media-upload'   => [
				'label'        => '上傳媒體（檔案內容）',
				'description'  => '把檔案內容（base64）上傳到媒體庫。只收這個網站允許的類型，依檔案內容判斷（副檔名和內容不符會拒收）；網頁與程式類一律不收，SVG 預設不收。MCP 請求上限 1 MB（base64 後約 750 KB），大檔請用 media-sideload。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'upload_files',
				'category'     => 'ys-mcp-core-media',
				'idempotent'   => false,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => array_merge(
						[
							'filename' => [ 'type' => 'string', 'minLength' => 3, 'maxLength' => 200, 'description' => '檔名（含副檔名，例 hero.png）。' ],
							'data'     => [ 'type' => 'string', 'minLength' => 4, 'description' => '檔案內容 base64（可帶 data:image/png;base64, 開頭）。' ],
						],
						$fields
					),
					'required'             => [ 'filename', 'data' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'upload' ],
				'permission'   => [ self::class, 'can_upload' ],
			],
			'media-sideload' => [
				'label'        => '從網址下載到媒體庫',
				'description'  => '從公開網址下載檔案到媒體庫（只收 http／https、埠 80／443；內部網路、雲端 metadata 位址一律拒絕；連線鎖在檢查過的位址、下載後核對實際連線位址（防 DNS rebinding），伺服器對外連線不是 cURL 或走代理時不下載；最多跟 3 次轉址、每一跳重新檢查；大小受設定頁上限限制）。類型檢查同 media-upload。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'upload_files',
				'category'     => 'ys-mcp-core-media',
				'idempotent'   => false,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => array_merge(
						[
							'url'      => [ 'type' => 'string', 'minLength' => 10, 'maxLength' => 2048, 'description' => '檔案網址（https://…）。' ],
							'filename' => [ 'type' => 'string', 'maxLength' => 200, 'description' => '存檔的檔名（選填，沒給＝從網址取）。' ],
						],
						$fields
					),
					'required'             => [ 'url' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'sideload' ],
				'permission'   => [ self::class, 'can_upload' ],
			],
			'media-update'   => [
				'label'        => '修改媒體文字欄位',
				'description'  => '修改媒體的 alt（替代文字）、標題、說明（caption）、描述（只改有送來的欄位）。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'upload_files',
				'category'     => 'ys-mcp-core-media',
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'media_id'    => $media_id,
						'title'       => $fields['title'],
						'alt'         => $fields['alt'],
						'caption'     => $fields['caption'],
						'description' => $fields['description'],
					],
					'required'             => [ 'media_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'update' ],
				'permission'   => [ self::class, 'can_edit' ],
			],
			'media-delete'   => [
				'label'        => '永久刪除媒體',
				'description'  => '永久刪除一個媒體檔與它的所有尺寸（無法復原）。用到它的文章會變成破圖，核准單會列出有幾篇在用。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'upload_files',
				'category'     => 'ys-mcp-core-media',
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'media_id' => $media_id ],
					'required'             => [ 'media_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'delete' ],
				'permission'   => [ self::class, 'can_delete' ],
				'validate'     => [ self::class, 'validate_delete' ],
				'preview'      => [ self::class, 'preview_delete' ],
			],
		];
	}

	/**
	 * 取媒體。
	 *
	 * @param mixed $input 輸入。
	 * @return \WP_Post|\WP_Error
	 */
	public static function resolve( $input ) {
		$id   = YSPermission::int_arg( $input, 'media_id' );
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type ) {
			return new \WP_Error( 'ys_mcp_media_not_found', '找不到媒體 #' . $id . '（用 media-list 查）。' );
		}
		return $post;
	}

	/* ───────────── 權限 ───────────── */

	/**
	 * 讀：upload_files＋這個媒體的 read_post（別人的私人附件不給看）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_read( $input = null ) {
		$check = YSPermission::cap( 'upload_files', '讀取媒體' );
		if ( true !== $check ) {
			return $check;
		}
		$post = self::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		return YSPermission::object_cap( 'read_post', $post->ID, '讀取這個媒體' );
	}

	/**
	 * 上傳：upload_files；要附加到某篇時還要能編輯那篇。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_upload( $input = null ) {
		$check = YSPermission::cap( 'upload_files', '上傳媒體' );
		if ( true !== $check ) {
			return $check;
		}
		$parent = YSPermission::int_arg( $input, 'post_id' );
		if ( $parent > 0 ) {
			$post = YSPostTools::resolve( [ 'post_id' => $parent ] );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			return YSPermission::object_cap( 'edit_post', $parent, '把媒體附加到這篇內容' );
		}
		return true;
	}

	/**
	 * 改：這個媒體的 edit_post。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_edit( $input = null ) {
		$post = self::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		return YSPermission::object_cap( 'edit_post', $post->ID, '修改這個媒體' );
	}

	/**
	 * 刪：這個媒體的 delete_post。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_delete( $input = null ) {
		$post = self::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		return YSPermission::object_cap( 'delete_post', $post->ID, '刪除這個媒體' );
	}

	/* ───────────── 執行 ───────────── */

	/**
	 * 媒體資料（上傳結果與 media-get 共用）。
	 *
	 * @param int $id 媒體 ID。
	 * @return array<string, mixed>
	 */
	public static function media_data( int $id ): array {
		$post  = get_post( $id );
		$meta  = wp_get_attachment_metadata( $id );
		$file  = (string) get_attached_file( $id );
		$sizes = [];
		if ( is_array( $meta ) && is_array( $meta['sizes'] ?? null ) ) {
			foreach ( array_keys( $meta['sizes'] ) as $size ) {
				$src = wp_get_attachment_image_src( $id, (string) $size );
				if ( is_array( $src ) ) {
					$sizes[ (string) $size ] = [
						'url'    => (string) $src[0],
						'width'  => (int) $src[1],
						'height' => (int) $src[2],
					];
				}
			}
		}
		return [
			'id'          => $id,
			'url'         => (string) wp_get_attachment_url( $id ),
			'filename'    => '' !== $file ? wp_basename( $file ) : '',
			'mime_type'   => $post instanceof \WP_Post ? $post->post_mime_type : '',
			'filesize'    => '' !== $file && file_exists( $file ) ? (int) filesize( $file ) : ( is_array( $meta ) ? (int) ( $meta['filesize'] ?? 0 ) : 0 ),
			'width'       => is_array( $meta ) && isset( $meta['width'] ) ? (int) $meta['width'] : null,
			'height'      => is_array( $meta ) && isset( $meta['height'] ) ? (int) $meta['height'] : null,
			'title'       => $post instanceof \WP_Post ? $post->post_title : '',
			'alt'         => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'caption'     => $post instanceof \WP_Post ? $post->post_excerpt : '',
			'description' => $post instanceof \WP_Post ? $post->post_content : '',
			'parent'      => $post instanceof \WP_Post ? (int) $post->post_parent : 0,
			'sizes'       => $sizes,
		];
	}

	/**
	 * media-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$post = self::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$usage = self::usage( $post->ID );
		return self::media_data( $post->ID ) + [
			'featured_in' => $usage['featured'],
			'used_in'     => $usage['content'],
		];
	}

	/**
	 * media-upload。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function upload( $input = null ) {
		$input  = is_array( $input ) ? $input : [];
		$blocks = self::description_check( $input );
		if ( is_wp_error( $blocks ) ) {
			return $blocks;
		}
		return self::with_warnings( YSMediaUploader::from_base64( (string) ( $input['data'] ?? '' ), (string) ( $input['filename'] ?? '' ), $input ), $blocks );
	}

	/**
	 * media-sideload。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function sideload( $input = null ) {
		$input  = is_array( $input ) ? $input : [];
		$blocks = self::description_check( $input );
		if ( is_wp_error( $blocks ) ) {
			return $blocks;
		}
		return self::with_warnings( YSMediaUploader::from_url( trim( (string) ( $input['url'] ?? '' ) ), trim( (string) ( $input['filename'] ?? '' ) ), $input ), $blocks );
	}

	/**
	 * media-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$post = self::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$input  = is_array( $input ) ? $input : [];
		$blocks = self::description_check( $input, $post );
		if ( is_wp_error( $blocks ) ) {
			return $blocks;
		}
		$postarr = [];
		foreach ( [ 'title' => 'post_title', 'caption' => 'post_excerpt', 'description' => 'post_content' ] as $key => $field ) {
			if ( array_key_exists( $key, $input ) ) {
				$postarr[ $field ] = (string) $input[ $key ];
			}
		}
		$changed = array_keys( array_intersect_key( $input, array_flip( [ 'title', 'caption', 'description', 'alt' ] ) ) );
		if ( [] === $changed ) {
			return new \WP_Error( 'ys_mcp_nothing_to_update', '沒有要修改的欄位（title、alt、caption、description）。' );
		}
		if ( [] !== $postarr ) {
			// 1.4.0 複審 D1：標題、說明、描述存完讀回再檢查會讀資料的短代碼（kses、其他外掛的 filter），不過就換回寫入前（YSPostRollback）。
			$snap = YSPostRollback::snapshot( $post->ID );
			if ( null !== $snap ) {
				YSPostRollback::arm( $post->ID, $snap, '媒體' );
			}
			$postarr['ID'] = $post->ID;
			$done          = wp_update_post( wp_slash( $postarr ), true );
			if ( is_wp_error( $done ) ) {
				YSPostRollback::disarm( $post->ID );
				return $done;
			}
			if ( null !== $snap ) {
				$recheck = YSPostRollback::recheck( $post->ID, $snap, $postarr, '媒體 #' . $post->ID );
				if ( null !== $recheck ) {
					return $recheck;
				}
			}
		}
		if ( array_key_exists( 'alt', $input ) ) {
			$alt = sanitize_text_field( (string) $input['alt'] );
			if ( '' === $alt ) {
				delete_post_meta( $post->ID, '_wp_attachment_image_alt' );
			} else {
				update_post_meta( $post->ID, '_wp_attachment_image_alt', wp_slash( $alt ) ); // 0.3.0-beta.10：update_post_meta 會拿掉反斜線。
			}
		}
		return [
			'message' => '已修改媒體 #' . $post->ID . '：' . implode( '、', $changed ) . '。',
			'media'   => self::media_data( $post->ID ),
		] + ( [] !== $blocks ? [ 'warnings' => $blocks ] : [] );
	}

	/**
	 * 上傳結果補上區塊檢查的警告。
	 *
	 * @param array<string, mixed>|\WP_Error $result 上傳結果。
	 * @param string[]                       $warnings 警告。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function with_warnings( $result, array $warnings ) {
		if ( is_array( $result ) && [] !== $warnings ) {
			$result['warnings'] = array_values( array_merge( (array) ( $result['warnings'] ?? [] ), $warnings ) );
		}
		return $result;
	}

	/**
	 * 描述（附件的 post_content，附件頁照樣跑區塊）的區塊檢查（0.3.0-beta.8，同 post-create 的 content）。
	 * 沒送 description、沒有區塊標記回空陣列；上傳類在下載或寫檔之前就擋。
	 *
	 * 0.3.0-beta.9：title、caption 也跑不安全 HTML 檢查（YSHtmlGuard，一律嚴格）；media-update 跟原值比，原本就有的只警告。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @param \WP_Post|null        $post  media-update 的附件（上傳時 null）。
	 * @return string[]|\WP_Error 警告。
	 */
	private static function description_check( array $input, ?\WP_Post $post = null ) {
		$warnings = [];
		foreach ( [ 'title' => 'post_title', 'caption' => 'post_excerpt', 'alt' => '' ] as $key => $column ) {
			if ( array_key_exists( $key, $input ) && is_scalar( $input[ $key ] ) ) {
				// alt 存在附件的 _wp_attachment_image_alt；不安全的 HTML 拒收，不靠 sanitize_text_field 偷偷拿掉。
				$old   = null === $post ? '' : ( '' === $column ? (string) get_post_meta( $post->ID, '_wp_attachment_image_alt', true ) : (string) $post->$column );
				$check = YSHtmlGuard::check_document( (string) $input[ $key ], $old, $key );
				if ( is_wp_error( $check ) ) {
					return $check;
				}
				$warnings = array_merge( $warnings, $check );
			}
		}
		if ( ! array_key_exists( 'description', $input ) || ! is_scalar( $input['description'] ) ) {
			return $warnings;
		}
		$check = YSBlockTools::check_content(
			(string) $input['description'],
			[
				'field'  => 'description',
				'old'    => null !== $post ? (string) $post->post_content : '',
				'update' => null !== $post,
			]
		);
		return is_wp_error( $check ) ? $check : array_values( array_merge( $warnings, $check['warnings'] ) );
	}

	/**
	 * media-delete 的核准前驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_delete( $input = null ) {
		$post = self::resolve( $input );
		return is_wp_error( $post ) ? $post : true;
	}

	/**
	 * media-delete 的核准單預覽：檔名、大小、被當精選圖片與出現在內文的篇數。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_delete( $input = null ) {
		$post = self::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$data  = self::media_data( $post->ID );
		$usage = self::usage( $post->ID );
		$rows  = [
			[ 'label' => __( '永久刪除', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 編號 2: 檔名 3: 格式 4: 大小 5: 數量 */ __( '#%1$s %2$s（%3$s，%4$s，%5$s 個縮圖尺寸）', 'ys-mcp' ), $post->ID, $data['filename'], $data['mime_type'], size_format( (int) $data['filesize'] ), count( $data['sizes'] ) ), 'tone' => 'danger' ],
			[ 'label' => __( '網址', 'ys-mcp' ), 'value' => $data['url'] ],
			[ 'label' => __( '當精選圖片的內容', 'ys-mcp' ), 'value' => self::usage_text( $usage['featured'] ), 'tone' => [] !== $usage['featured'] ? 'warning' : 'normal' ],
			[ 'label' => __( '內文用到的內容', 'ys-mcp' ), 'value' => self::usage_text( $usage['content'] ), 'tone' => [] !== $usage['content'] ? 'warning' : 'normal' ],
		];
		$warn  = [ __( '永久刪除無法復原，檔案與所有縮圖都會從伺服器刪掉。', 'ys-mcp' ) ];
		if ( [] !== $usage['featured'] || [] !== $usage['content'] ) {
			$warn[] = __( '還有內容在用這個檔案，刪除後會變成破圖。', 'ys-mcp' );
		}
		return [
			'summary'  => sprintf( /* translators: 1: 編號 2: 檔名 */ __( '永久刪除媒體 #%1$s %2$s', 'ys-mcp' ), $post->ID, mb_substr( (string) $data['filename'], 0, 80 ) ),
			'rows'     => $rows,
			'warnings' => $warn,
		];
	}

	/**
	 * media-delete。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete( $input = null ) {
		$post = self::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$file   = (string) get_attached_file( $post->ID );
		$result = wp_delete_attachment( $post->ID, true );
		if ( ! $result ) {
			return new \WP_Error( 'ys_mcp_delete_failed', '無法刪除媒體 #' . $post->ID . '。' );
		}
		clearstatcache();
		return [
			'message'      => '已永久刪除媒體 #' . $post->ID . '（' . wp_basename( $file ) . '）。',
			'media_id'     => $post->ID,
			'deleted'      => true,
			'file_removed' => '' === $file || ! file_exists( $file ),
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 誰在用這個媒體（精選圖片、內文的 wp-image-ID 或網址），各最多 20 篇。
	 *
	 * @param int $id 媒體 ID。
	 * @return array{featured: array<int, array<string, mixed>>, content: array<int, array<string, mixed>>}
	 */
	private static function usage( int $id ): array {
		global $wpdb;
		$featured = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_title, p.post_type, p.post_status FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_thumbnail_id' AND m.meta_value = %s AND p.post_type <> 'revision' LIMIT 20", (string) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$url      = (string) wp_get_attachment_url( $id );
		$base     = '' !== $url ? preg_replace( '/\.[a-z0-9]+$/i', '', $url ) : '';
		$like_id  = '%' . $wpdb->esc_like( 'wp-image-' . $id . '"' ) . '%';
		$like_id2 = '%' . $wpdb->esc_like( '"id":' . $id . ',' ) . '%';
		$like_url = '' !== $base ? '%' . $wpdb->esc_like( (string) $base ) . '%' : $like_id;
		$content  = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_type, post_status FROM {$wpdb->posts} WHERE post_type NOT IN ('revision','attachment') AND post_status <> 'auto-draft' AND ( post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s ) LIMIT 20", $like_id, $like_id2, $like_url ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// 交易類型與不公開的自訂類型（0.2.0-beta.3）：只留「有用到」的事實，不給標題。
		$map      = static fn( $rows ) => array_map(
			static fn( $r ) => [
				'id'     => (int) $r['ID'],
				'title'  => YSPostTools::is_restricted_type( (string) $r['post_type'] ) ? __( '（不公開的內容）', 'ys-mcp' ) : (string) $r['post_title'],
				'type'   => (string) $r['post_type'],
				'status' => (string) $r['post_status'],
			],
			is_array( $rows ) ? $rows : []
		);
		return [
			'featured' => $map( $featured ),
			'content'  => $map( $content ),
		];
	}

	/**
	 * 使用清單的文字。
	 *
	 * @param array<int, array<string, mixed>> $rows 內容。
	 */
	private static function usage_text( array $rows ): string {
		if ( [] === $rows ) {
			return __( '（無）', 'ys-mcp' );
		}
		$out = [];
		foreach ( $rows as $row ) {
			$out[] = sprintf( /* translators: 1: 編號 2: 標題 3: 類型 */ __( '#%1$s「%2$s」（%3$s）', 'ys-mcp' ), $row['id'], mb_substr( (string) $row['title'], 0, 40 ), $row['type'] );
		}
		return sprintf( count( $rows ) >= 20 ? /* translators: 1: 篇數 2: 名單 */ __( '%1$s 篇以上：%2$s', 'ys-mcp' ) : /* translators: 1: 篇數 2: 名單 */ __( '%1$s 篇：%2$s', 'ys-mcp' ), count( $rows ), implode( __( '、', 'ys-mcp' ), $out ) );
	}
}
