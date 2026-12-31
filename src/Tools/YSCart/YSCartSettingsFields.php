<?php
/**
 * 設定頁的欄位（1.5.0）：後台表單 → 給 AI 看的欄位清單
 *
 * - meta()：每個欄位在後台畫面上叫什麼、在哪一個小節、有哪些選項、限制、能不能改（不能改的寫原因）。
 *   給 AI 的清單（rows()）、核准單（YSCartFormMemo 記下來的）、送出前的檢查（YSCartFieldLimits）都用同一份，三邊說的話一樣。
 * - can_add()：可以新增的列（自取地點、休假日…）有哪些欄位。
 * - 金鑰、密碼只說填了沒有；商店代號、帳號遮到剩後 4 碼。兩種都不能經 MCP 改。
 * - 隱藏欄位不列（裡面有一次性驗證碼、版本編號），只有總表指定的排序欄位與 Logo 編號例外。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartSettingsFields {

	/** 金鑰、密碼不能改的原因。 */
	public const WHY_SECRET = '金鑰或密碼：請到後台自己填。';

	/** 商店代號、帳號不能改的原因。 */
	public const WHY_CREDENTIAL = '商店代號或帳號：請到後台自己填。';

	/** 核准單與錯誤訊息要用的項目（YSCartFormMemo 存的就是這些）。 */
	public const MEMO_KEYS = [ 'name', 'label', 'kind', 'names', 'locked', 'min', 'max', 'step', 'maxlength', 'input', 'required', 'pattern', 'format', 'csv', 'hint', 'why', 'of' ];

	/** 每一筆有固定位置的種類（連順序一起比）。 */
	public const ORDERED = [ 'order', 'list', 'select_list' ];

	/** 選項超過這麼多個、又跟前面的欄位一模一樣時不重複列。 */
	private const REPEAT = 8;

	/** 只有「啟用」這類字的開關標籤，不用另外說。 */
	private const PLAIN_LABELS = [ '啟用', '開啟', '使用', '是', '顯示' ];

	/* ───────────── 讀 ───────────── */

	/**
	 * 表單上每個欄位的說明與限制（文件順序）。
	 *
	 * @param YSCartForm $form 表單。
	 * @param string     $key  區塊代碼。
	 * @return array<string, array<string, mixed>> 欄位名 => { label, area, kind, type, value, names（選項值 => 名稱）, info, locked, notes, hint, caption, min, max, step, maxlength, input, required, placeholder, secret, credential, filled, why }
	 */
	public static function meta( YSCartForm $form, string $key ): array {
		$rule  = (array) YSCartSettingsMap::rule( $key );
		$order = (array) ( $rule['order'] ?? [] );
		$lists = array_merge( [], ...(array) ( $rule['lists'] ?? [] ) );
		$allow = YSCartSettingsMap::hidden_ok( $key );
		$out   = [];
		$all   = [];
		foreach ( $form->names() as $name ) {
			$f    = $form->field( $name );
			$pass = null !== $f && 'hidden' === $f['type'] && [] !== array_filter( $allow, static fn( string $re ): bool => 1 === preg_match( $re, $name ) );
			if ( null !== $f && ( $pass || ! YSCartFormOps::is_system( $f ) ) && ! ( isset( $rule['skip'] ) && 1 === preg_match( (string) $rule['skip'], $name ) ) ) {
				$all[ $name ] = [ $f, $form->describe( $name ) ];
			}
		}
		$same = array_count_values( array_filter( array_map( static fn( array $one ): string => (string) ( $one[1]['title'] ?? '' ), $all ) ) );
		foreach ( $all as $name => [ $f, $d ] ) {
			$many  = in_array( $f['kind'], [ 'checkbox_group', 'radio' ], true );
			$title = (string) ( $d['title'] ?? '' );
			if ( '' !== $title && ! $many && $same[ $title ] > 1 && '' !== $f['label'] && $f['label'] !== $title ) {
				$d    += [ 'area' => $title ]; // 好幾個欄位共用一個標題（同一組）：用欄位自己的字。
				$title = $f['label'];
			}
			$title = (string) ( $rule['titles'][ $name ] ?? ( '' === $title && $many ? ( $d['area'] ?? '' ) : $title ) );
			$m     = array_intersect_key( $d, array_flip( [ 'area', 'hint', 'notes', 'min', 'max', 'step', 'maxlength', 'input', 'required', 'pattern', 'format', 'csv', 'placeholder' ] ) );
			$text  = (string) preg_replace( '/^[\s*＊]+|(\s+選配|[\s*＊:：])+$/u', '', '' !== $title ? $title : (string) $f['label'] );
			$m    += [
				'label' => '' !== $text ? $text : $name,
				'kind'  => $f['kind'],
				'type'  => $f['type'],
				'value' => $f['value'],
				'names' => array_column( $f['choices'], 'label', 'value' ),
			];
			if ( isset( $order[ $name ] ) ) {
				$m = [ 'kind' => 'order', 'value' => self::order( $f['value'] ), 'of' => $order[ $name ] ] + $m;
			} elseif ( in_array( $name, $lists, true ) ) {
				$m = [ 'kind' => in_array( $f['kind'], [ 'select', 'select_list' ], true ) ? 'select_list' : 'list', 'value' => array_values( (array) $f['value'] ) ] + $m;
			}
			if ( 'checkbox' === $f['kind'] && '' !== $title && $f['label'] !== $title && ! in_array( $f['label'], self::PLAIN_LABELS, true ) ) {
				$m['caption'] = $f['label'];
			}
			foreach ( $many ? $form->rows( $name ) : [] as $value => $row ) {
				if ( isset( $row['info'] ) ) {
					$m['info'][ $value ] = $row['info'];
				}
				if ( ! empty( $row['locked'] ) ) {
					$m['locked'][ $value ] = (string) ( $row['info'] ?? '' );
				}
			}
			$m['secret']     = 'checkbox' !== $f['kind'] && YSCartFormOps::is_secret( $name, $f['type'], $f['value'] );
			$m['credential'] = 'checkbox' !== $f['kind'] && ! $m['secret'] && YSCartSettingsMap::is_credential( $key, $name );
			if ( $m['secret'] || $m['credential'] ) {
				$m['filled'] = self::filled( $name, $m );
			}
			if ( YSCartSettingsMap::is_blind( $key, $name ) ) {
				$m['note'] = 'YS CART 存好後不會再印出來：空白不代表沒有填。沒有要改就不要放進 changes。';
			} elseif ( isset( $rule['shows'][ $name ] ) ) {
				$m['note'] = $rule['shows'][ $name ][1];
			}
			$why = self::why( $key, $name, $m, $f['disabled'] && ! in_array( $name, $lists, true ) ); // 清單裡停用的那一格，改了別的欄位就會打開（折抵上限的「無限制」）。
			if ( null !== $why ) {
				$m['why'] = $why;
			}
			$out[ $name ] = $m;
		}
		foreach ( array_intersect_key( $order, $out ) as $name => $of ) {
			$out[ $name ]['names'] = (array) ( $out[ $of ]['names'] ?? [] ); // 排序欄位印的是代號：名稱用同一頁的勾選清單。
		}
		foreach ( array_intersect( (array) ( $rule['images'] ?? [] ), array_keys( $out ) ) as $name ) {
			$out[ $name ]['note'] = '填媒體庫圖片的編號（新圖片先用 media-sideload 或 media-upload 上傳）；0＝不放圖片。';
		}
		return YSCartOnlyWhen::noted( $key, self::label_all( $out, (array) ( $rule['each'] ?? [] ), (array) ( $rule['called'] ?? [] ) ) );
	}

	/**
	 * 為什麼不能改；可以改回 null。
	 *
	 * @param string               $key      區塊代碼。
	 * @param string               $name     欄位名。
	 * @param array<string, mixed> $m        meta() 的一筆。
	 * @param bool                 $disabled 在後台是不能改的狀態。
	 */
	private static function why( string $key, string $name, array $m, bool $disabled ): ?string {
		$why = YSCartSettingsMap::write_error( $key, $name );
		if ( $m['secret'] || $m['credential'] ) {
			return $m['secret'] ? self::WHY_SECRET : self::WHY_CREDENTIAL;
		}
		if ( null === $why && ! $disabled && 'radio' === $m['kind'] && isset( $m['locked'] ) && [] === array_diff_key( $m['names'], $m['locked'], [ (string) $m['value'] => true ] ) ) {
			return '其他選項在後台是不能選的狀態。';
		}
		return $why ?? ( $disabled ? '在後台是不能改的狀態' . ( isset( $m['hint'] ) ? '：' . $m['hint'] : '。' ) : null );
	}

	/**
	 * 金鑰、帳號填了沒有（純函式）：先看 YS CART 寫在欄位上的字，再看印出來的值；看不出來回 null。
	 *
	 * @param string               $name 欄位名。
	 * @param array<string, mixed> $m    { value, hint, placeholder }。
	 */
	public static function filled( string $name, array $m ): ?bool {
		$place = (string) ( $m['placeholder'] ?? '' );
		$text  = $place . ' ' . (string) ( $m['hint'] ?? '' );
		if ( 1 === preg_match( '/(尚未|還沒|未)(設定|儲存|填)|無法讀取|讀不到/u', $text ) ) {
			return false;
		}
		if ( 1 === preg_match( '/已(設定|儲存|存)|\*{4,}|•{4,}/u', $text ) || ( is_scalar( $m['value'] ) && '' !== (string) $m['value'] ) ) {
			return true;
		}
		if ( 1 === preg_match( '/^(請貼上|請輸入)/u', $place ) || 'password' !== ( $m['type'] ?? '' ) ) {
			return false;
		}
		return '' !== YSCartEnv::setting( $name ) ? true : null;
	}

	/**
	 * 排序欄位的值（YS CART 印成 JSON 清單）→ 代號清單（純函式）。
	 *
	 * @param mixed $value 欄位值。
	 * @return string[]
	 */
	public static function order( $value ): array {
		$list = is_array( $value ) ? $value : json_decode( is_scalar( $value ) ? (string) $value : '', true );
		return is_array( $list ) ? array_values( array_map( 'strval', array_filter( $list, 'is_scalar' ) ) ) : [];
	}

	/**
	 * 看名稱就知道是哪一格（純函式）：每種方式各一組的加方式名稱；一列一列的加那一列的名稱（沒有名稱的加小節標題）；
	 * 還是有同名的，先加小節標題，再加第幾筆。
	 *
	 * @param array<string, array<string, mixed>> $meta   meta() 的資料。
	 * @param array<int, mixed>                   $each   [ 勾選清單的欄位名, 欄位族 ]。
	 * @param array<string, string>               $called 列的前綴 => 用哪一個下拉選到的當那一列的名稱（尺寸組用尺寸）。
	 * @return array<string, array<string, mixed>>
	 */
	private static function label_all( array $meta, array $each, array $called ): array {
		$names = (array) ( $meta[ (string) ( $each[0] ?? '' ) ]['names'] ?? [] );
		foreach ( $meta as $name => $m ) {
			if ( 1 === preg_match( '/^([a-z_]+)\[([^\[\]]+)\]$/D', (string) $name, $hit ) && in_array( $hit[1], (array) ( $each[1] ?? [] ), true ) ) {
				$meta[ $name ]['label'] .= '（' . ( $names[ $hit[2] ] ?? $hit[2] ) . '）';
			}
		}
		$first = $meta;
		$index = static fn( string $name ): ?array => 1 === preg_match( '/^((.+?)\[(\d+)\])(?=\[)/', $name, $hit ) ? $hit : null;
		$title = static function ( string $name ) use ( $meta, $called, $index ): string { // 那一列的名稱；這一格自己就是名稱、或那一列沒有名稱時回空字串。
			$hit = $index( $name );
			foreach ( null === $hit ? [] : [ 'name', 'title', 'label', $called[ $hit[2] ] ?? '' ] as $field ) {
				$own  = $hit[1] . "[{$field}]";
				$text = isset( $meta[ $own ] ) && $name !== $own && is_string( $meta[ $own ]['value'] ) && '' !== $meta[ $own ]['value'] ? trim( self::text( $meta[ $own ], $meta[ $own ]['value'], true ) ) : '';
				if ( '' !== $text ) {
					return mb_substr( $text, 0, 30 );
				}
			}
			return '';
		};
		foreach ( $meta as $name => $m ) {
			$more = null === $index( (string) $name ) ? '' : $title( (string) $name );
			$more = '' !== $more || null === $index( (string) $name ) ? $more : (string) ( $m['area'] ?? '' );
			if ( '' !== $more && false === strpos( $m['label'], $more ) ) {
				$meta[ $name ]['label'] .= '（' . $more . '）';
			}
		}
		$row   = static fn( string $name ): string => null === $index( $name ) || '' !== $title( $name ) ? '' : '第 ' . ( (int) $index( $name )[3] + 1 ) . ' 筆';
		$inner = static fn( string $name ): string => (string) ( $first[ preg_replace( '/\[[^\[\]]+\]$/', '[on]', $name ) ]['label'] ?? '' ); // 一格裡的小項目：加那一格的名稱（口味表的尺寸）。
		foreach ( [ static fn( string $name ): string => (string) ( $meta[ $name ]['area'] ?? '' ), $row, $inner ] as $more ) {
			$count = array_count_values( array_column( $meta, 'label' ) );
			foreach ( $meta as $name => $m ) {
				$add = $count[ $m['label'] ] > 1 ? $more( (string) $name ) : '';
				if ( '' !== $add && false === strpos( $m['label'], $add ) ) {
					$meta[ $name ]['label'] = $m['label'] . '（' . $add . '）';
				}
			}
		}
		return $meta;
	}

	/* ───────────── 一列一列的（自取地點、休假日…） ───────────── */

	/**
	 * 可以刪掉的列（純函式）：列的前綴 => 裡面填了什麼（給人看、也拿來確認刪的是同一筆）。
	 *
	 * @param array<string, array<string, mixed>> $meta meta()。
	 * @param array<string, array<string, mixed>> $new  新增一列時的欄位（template_regex => 說明；標籤用它的，不帶第幾筆）。
	 * @param string                              $key  區塊代碼。
	 * @return array<string, string>
	 */
	public static function removable( array $meta, array $new, string $key ): array {
		$out = [];
		foreach ( array_keys( (array) ( ( (array) YSCartSettingsMap::rule( $key ) )['rows'] ?? [] ) ) as $prefix ) {
			foreach ( $meta as $name => $m ) {
				if ( 1 !== preg_match( '/^' . preg_quote( $prefix, '/' ) . '\[[^\[\]]+\](?=\[)/', (string) $name, $hit ) ) {
					continue;
				}
				$out[ $hit[0] ] ??= '';
				$text             = self::text( $m, $m['value'], true );
				if ( ! $m['secret'] && ! $m['credential'] && '' !== $text ) {
					$out[ $hit[0] ] .= ( '' !== $out[ $hit[0] ] ? '、' : '' ) . ( ( self::find( $new, (string) $name ) ?? $m )['label'] ) . '：' . $text;
				}
			}
		}
		return array_map( static fn( string $text ): string => mb_substr( $text, 0, 400 ), $out );
	}

	/**
	 * 欄位的說明（純函式）：先找同名的，再找符合樣板的（新增的一列）。
	 *
	 * @param array<string, array<string, mixed>> $fields 欄位名或樣板 regex => 說明。
	 * @param string                              $name   欄位名。
	 * @return array<string, mixed>|null
	 */
	public static function find( array $fields, string $name ): ?array {
		foreach ( isset( $fields[ $name ] ) ? [ $name => $fields[ $name ] ] : $fields as $re => $m ) {
			if ( $re === $name || ( '/' === ( (string) $re )[0] && 1 === preg_match( (string) $re, $name ) ) ) {
				return $m;
			}
		}
		return null;
	}

	/**
	 * 一個值寫成人看得懂的字（純函式）：選項用名稱，開關寫開或關；空的回空字串。
	 *
	 * @param array<string, mixed> $m     meta() 或 YSCartFormMemo 的一筆。
	 * @param mixed                $value 值。
	 * @param bool                 $plain 1.8.0：true＝一律用中文原文（記下來、之後要拿來比對的）。
	 */
	public static function text( array $m, $value, bool $plain = false ): string {
		if ( 'checkbox' === ( $m['kind'] ?? '' ) ) {
			$on = true === YSCartFieldLimits::on_off( $value );
			if ( $plain ) {
				return $on ? '開' : '關';
			}
			return $on ? __( '開', 'ys-mcp' ) : __( '關', 'ys-mcp' );
		}
		$names = (array) ( $m['names'] ?? [] );
		$one   = static fn( $v ): string => (string) ( $names[ YSCartForm::scalar( $v ) ] ?? YSCartForm::scalar( $v ) );
		return is_array( $value ) ? implode( $plain ? '、' : __( '、', 'ys-mcp' ), array_map( $one, $value ) ) : ( null === $value ? '' : $one( $value ) );
	}

	/**
	 * 一格放好幾個值的欄位：整理成「a, b」（純函式；給陣列、用全形逗號或空白分開都可以），跟後台印出來的一樣，才比得起來。
	 *
	 * @param array<string, mixed> $m     欄位。
	 * @param mixed                $value 值。
	 * @return mixed 不是這種欄位的原樣回傳。
	 */
	public static function csv( array $m, $value ) {
		if ( empty( $m['csv'] ) ) {
			return $value;
		}
		$parts = is_array( $value ) ? array_map( [ YSCartForm::class, 'scalar' ], $value ) : (array) preg_split( '/[,，、\s]+/u', YSCartForm::scalar( $value ) );
		return implode( ', ', array_unique( array_filter( $parts, static fn( string $one ): bool => '' !== $one ) ) );
	}

	/**
	 * 兩個值一樣嗎（純函式）：排序、清單連順序一起比。
	 *
	 * @param array<string, mixed> $m meta() 或 YSCartFormMemo 的一筆。
	 * @param mixed                $a 值。
	 * @param mixed                $b 值。
	 */
	public static function same( array $m, $a, $b ): bool {
		return in_array( $m['kind'] ?? '', self::ORDERED, true ) ? YSCartForm::same_list( $a, $b ) : YSCartForm::same_value( $a, $b );
	}

	/**
	 * 這一筆叫什麼（純函式）：名稱類欄位的值；沒有回空字串。
	 *
	 * @param array<string, array<string, mixed>> $meta meta()。
	 */
	public static function title( array $meta ): string {
		foreach ( $meta as $name => $m ) {
			if ( 1 === preg_match( '/(^|[_\[])(name|title|label)\]?$/', (string) $name ) && 'text' === $m['type'] && '' !== trim( (string) $m['value'] ) ) {
				return mb_substr( trim( (string) $m['value'] ), 0, 40 );
			}
		}
		return '';
	}

	/* ───────────── 給 AI 看 ───────────── */

	/**
	 * 可以新增的列：後台「新增」按鈕用的樣板，每一種列有哪些欄位（value 是新的一列的預設值）。
	 *
	 * @param YSCartForm $form        表單。
	 * @param string     $key         區塊代碼。
	 * @param int        $max_choices 每個欄位最多列幾個選項。
	 * @return array<int, array<string, mixed>>
	 */
	public static function can_add( YSCartForm $form, string $key, int $max_choices ): array {
		$out   = [];
		$names = YSCartSettingsMap::row_names( $key );
		$drop  = (array) ( ( (array) YSCartSettingsMap::rule( $key ) )['rows'] ?? [] );
		foreach ( self::meta( $form->sample(), $key ) as $name => $m ) {
			if ( isset( $m['why'] ) || 1 !== preg_match( '/^(.+?)\[(__[A-Za-z][A-Za-z0-9_]*?__)\]/', (string) $name, $hit ) ) {
				continue;
			}
			$out[ $hit[1] ] ??= [
				'row'       => $hit[0],
				'label'     => $names[ $hit[1] ] ?? ( $m['area'] ?? $hit[1] ),
				'removable' => isset( $drop[ $hit[1] ] ),
				'meta'      => [],
			];
			$out[ $hit[1] ]['meta'][ $name ] = $m;
		}
		foreach ( $out as $prefix => $row ) {
			$out[ $prefix ]['fields'] = self::rows( $row['meta'], $max_choices );
			unset( $out[ $prefix ]['meta'] );
		}
		return array_values( $out );
	}

	/**
	 * 欄位清單。
	 *
	 * @param array<string, array<string, mixed>> $meta        meta()。
	 * @param int                                 $max_choices 每個欄位最多列幾個選項。
	 * @return array<int, array<string, mixed>>
	 */
	public static function rows( array $meta, int $max_choices ): array {
		$out   = [];
		$told  = [];
		$seen  = [];
		$areas = count( array_unique( array_column( $meta, 'area' ) ) );
		foreach ( $meta as $name => $m ) {
			$row = [
				'name'  => (string) $name,
				'label' => $m['label'],
			];
			if ( $areas > 1 && isset( $m['area'] ) ) {
				$row['area'] = $m['area'];
			}
			$row['kind'] = $m['kind'];
			if ( $m['secret'] || $m['credential'] ) {
				$row['filled'] = $m['filled'];
				if ( $m['credential'] && is_scalar( $m['value'] ) && '' !== (string) $m['value'] ) {
					$row['value'] = YSCartFormOps::mask_tail( $m['value'] );
				}
			} else {
				$row['value'] = $m['value'];
				$row         += array_intersect_key( $m, array_flip( [ 'caption', 'min', 'max', 'step', 'maxlength', 'input', 'required', 'pattern', 'format', 'of' ] ) );
				if ( '' === $m['value'] && isset( $m['placeholder'] ) ) {
					$row['placeholder'] = $m['placeholder'];
				}
				$many = 'order' !== $m['kind'] && count( $m['names'] ) > self::REPEAT ? md5( (string) wp_json_encode( [ $m['names'], $m['info'] ?? [], $m['locked'] ?? [] ] ) ) : '';
				if ( isset( $seen[ $many ] ) ) {
					$row['choices_same_as'] = $seen[ $many ]; // 每一頁、每一條規則的下拉都是同一份選項：只列一次。
				} elseif ( '' !== $many ) {
					$seen[ $many ] = (string) $name;
				}
				foreach ( 'order' === $m['kind'] || isset( $row['choices_same_as'] ) ? [] : array_slice( $m['names'], 0, $max_choices, true ) as $value => $label ) {
					$one  = [
						'value' => (string) $value,
						'label' => $label,
					];
					$info = (string) ( $m['info'][ $value ] ?? ( $m['notes'][ $value ] ?? '' ) );
					if ( '' !== $info ) {
						$one['info'] = $info;
					}
					if ( isset( $m['locked'][ $value ] ) ) {
						$one['locked'] = true;
					}
					$row['choices'][] = $one;
				}
				if ( 'order' !== $m['kind'] && count( $m['names'] ) > $max_choices ) {
					$row['choices_truncated'] = count( $m['names'] );
				}
			}
			if ( isset( $m['hint'] ) && ! isset( $told[ $m['hint'] ] ) ) {
				$row['hint']         = $m['hint'];
				$told[ $m['hint'] ] = true;
			}
			if ( isset( $m['note'] ) ) {
				$row['note'] = $m['note'];
			}
			$row['writable'] = ! isset( $m['why'] );
			if ( isset( $m['why'] ) ) {
				$row['why_not'] = $m['why'];
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * 還沒填的欄位（金鑰、帳號，與後台標必填的）。
	 *
	 * @param array<string, array<string, mixed>> $meta meta()。
	 * @return string[]
	 */
	public static function not_filled( array $meta ): array {
		$empty = static fn( array $m ): bool => isset( $m['required'] ) && in_array( $m['value'], [ '', null, [] ], true );
		return array_values( array_column( array_filter( $meta, static fn( array $m ): bool => false === ( $m['filled'] ?? null ) || ( ! isset( $m['filled'] ) && $empty( $m ) ) ), 'label' ) );
	}
}
