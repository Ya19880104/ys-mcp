<?php
/**
 * core：看試算表的內容（spreadsheet-read；讀）
 *
 * 讓 AI 在匯入前先看 .xlsx 或 CSV 裡面有什麼：工作表、欄名、一段一段的列。讀檔在 YangSheep\MCP\Import\Sheet，這裡只管輸入、遮蔽與輸出大小。
 *
 * - 權限：要能上傳檔案；附件要能編輯；include_pii 要 manage_options（同 fields-get）。
 * - 遮蔽：最前面 50 列裡有一格是個資、密碼、金鑰的名稱，那一欄從那裡以下都遮（header_row 指錯列也一樣）；密碼、金鑰的名稱右邊那一格也遮；
 *   其他地方整格是 Email 或手機號碼的那一格也遮。include_pii 只放行個資。寫在一般文字裡的看不出來。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Import\Sheet\YSSheet;
use YangSheep\MCP\Import\Sheet\YSSheetRef;
use YangSheep\MCP\Import\Sheet\YSSheetSource;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSSpreadsheetTools {

	/** 一格最多給幾個字。 */
	private const MAX_CELL = 300;

	/** 一次的列合計最多幾個位元組（超過就少給幾列，下一次接著讀）。 */
	private const MAX_BYTES = 60000;

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		return [
			'spreadsheet-read' => [
				'label'        => '看試算表',
				'description'  => '看 Excel（.xlsx）或 CSV 檔的內容：有哪些工作表、欄名、一段一段的列（空白格不列）、總列數、要注意的事，以及 file_hash。匯入商品前先用這個看欄名與內容，再決定對應。數字給實際的值（不含幣別、千分位），日期是 YYYY-MM-DD，公式是檔案裡存好的結果。看起來是個資、密碼、金鑰的欄會遮蔽（看前 50 列的欄名判斷，masked 會列出來）；名稱很特別、或寫在一般文字裡的判斷不出來。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'upload_files',
				'category'     => 'ys-mcp-core-media',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'attachment_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => '媒體庫裡的檔案（.xlsx、.csv、.txt、.tsv）。attachment_id 與 url 給一個。' ],
						'url'           => [ 'type' => 'string', 'maxLength' => 2048, 'description' => '檔案的 http／https 網址（安全下載：只收公開網址）。' ],
						'sheet'         => [ 'type' => 'string', 'maxLength' => 100, 'description' => '工作表名稱（沒給＝第一張看得到的）。' ],
						'header_row'    => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 1048576, 'description' => '欄名在第幾列（Excel 左邊的列號）。沒給時 .xlsx 自動找，CSV 用第 1 列。' ],
						'from_row'      => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 1048576, 'description' => '從第幾列開始給（接著讀時用上一次的 next_row）。' ],
						'limit'         => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50, 'description' => '最多給幾列。' ],
						'encoding'      => [ 'type' => 'string', 'enum' => [ 'auto', 'utf-8', 'big5' ], 'default' => 'auto', 'description' => 'CSV 的編碼（auto：UTF-8，不是就當 Big5）。' ],
						'include_pii'   => [ 'type' => 'boolean', 'default' => false, 'description' => 'true＝顯示個資（姓名、電話、地址、Email…）的原值；要 manage_options。' ],
					],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'read' ],
				'permission'   => [ self::class, 'can_read' ],
			],
		];
	}

	/**
	 * 權限。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_read( $input = null ) {
		$can = YSPermission::cap( 'upload_files', '讀試算表' );
		if ( true !== $can ) {
			return $can;
		}
		if ( ! empty( $input['include_pii'] ) && ! current_user_can( 'manage_options' ) ) {
			return YSPermission::deny( 'manage_options', '讀取個資（include_pii）' );
		}
		$att = YSPermission::int_arg( $input, 'attachment_id' );
		return $att > 0 && 'attachment' === get_post_type( $att ) ? YSPermission::object_cap( 'edit_post', $att, '讀這個檔案' ) : true;
	}

	/**
	 * spreadsheet-read。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function read( $input = null ) {
		$input  = is_array( $input ) ? $input : [];
		$source = YSSheetSource::read( $input );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$hash = hash( 'sha256', $source['raw'] );
		$show = ! empty( $input['include_pii'] ) && current_user_can( 'manage_options' );
		$page = YSSheet::page(
			$source,
			array_intersect_key( $input, array_flip( [ 'sheet', 'header_row', 'from_row', 'limit', 'encoding' ] ) ) + [
				'count'    => true,
				'private'  => [ YSSheetLabel::class, 'kind' ],
				'show_pii' => $show,
			]
		);
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		// 當成欄名的那一列可能其實是資料（檔案沒有欄名、header_row 指錯）：一樣要遮。
		$mask   = $page['mask'];
		$header = [];
		foreach ( $page['header'] as $col => $name ) {
			$header[] = $mask->hides( $page['header_row'], $col ) ? YSSecretMasker::mask_string( $name ) : mb_substr( $name, 0, self::MAX_CELL );
		}
		$names  = self::names( $header, $page['width'] );
		$masked = array_filter( array_map( static fn( int $col ): bool => $mask->has( $col ) || $mask->hides( $page['header_row'], $col ), array_keys( $names ) ) );
		$cut    = [];
		$rows   = [];
		$bytes  = 0;
		$next   = $page['next'];
		foreach ( $page['records'] as $record ) {
			$cells = [];
			foreach ( $record['cells'] as $col => $text ) {
				if ( $mask->hides( $record['line'], $col ) || ( ! $show && YSSheetLabel::is_contact( $text ) ) ) {
					$masked[ $col ] = true;
					$text           = YSSecretMasker::mask_string( $text );
				} elseif ( mb_strlen( $text ) > self::MAX_CELL ) {
					$cut[] = YSSheetRef::letters( $col ) . $record['line'];
					$text  = mb_substr( $text, 0, self::MAX_CELL ) . '…';
				}
				$cells[ $names[ $col ] ] = $text;
			}
			$bytes += strlen( (string) wp_json_encode( $cells, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			if ( $bytes > self::MAX_BYTES && [] !== $rows ) {
				$next = $record['line'];
				break;
			}
			$rows[] = [
				'row'   => $record['line'],
				'cells' => (object) $cells,
			];
		}
		ksort( $masked );
		$notes = $page['notes'];
		if ( $bytes > self::MAX_BYTES && $next !== $page['next'] ) {
			$notes[] = '這一段的內容比較多，先給 ' . count( $rows ) . ' 列；用 from_row: ' . $next . ' 接著讀。';
		}
		if ( [] !== $cut ) {
			$notes[] = count( $cut ) . ' 格超過 ' . self::MAX_CELL . ' 字，這裡只顯示前面（' . implode( '、', array_slice( $cut, 0, 3 ) ) . ( count( $cut ) > 3 ? '…' : '' ) . '）；匯入時用完整的內容。';
		}
		if ( [] !== $masked ) {
			$notes[] = '像個資或密碼的內容已遮蔽（欄名在 masked）。需要看個資時加 include_pii: true（要網站管理員帳號）；像密碼、金鑰的加了也不顯示。';
		}
		$out = [
			'type'       => $page['type'],
			'file_hash'  => $hash,
			'header_row' => $page['header_row'],
			'columns'    => array_map(
				static fn( int $col ): array => [
					'column' => YSSheetRef::letters( $col ),
					'name'   => $header[ $col ] ?? '',
				],
				array_keys( $names )
			),
			'rows'       => $rows,
			'total_rows' => $page['total'],
			'has_more'   => null !== $next,
			'next_row'   => $next,
			'masked'     => array_map( static fn( int $col ): string => $names[ $col ], array_keys( $masked ) ),
			'notes'      => $notes,
		];
		return array_intersect_key( $page, array_flip( [ 'sheets', 'sheet', 'encoding', 'delimiter' ] ) ) + $out;
	}

	/**
	 * 每一欄在列裡用的名稱：欄名；空白或重複的加上欄的位置，才不會互相蓋掉。
	 *
	 * @param string[] $header 欄名。
	 * @param int      $width  到第幾欄。
	 * @return string[]
	 */
	private static function names( array $header, int $width ): array {
		$times = array_count_values( $header );
		$out   = [];
		for ( $col = 0; $col < $width; $col++ ) {
			$name  = $header[ $col ] ?? '';
			$out[] = '' === $name ? YSSheetRef::letters( $col ) . ' 欄' : $name . ( $times[ $name ] > 1 ? '（' . YSSheetRef::letters( $col ) . ' 欄）' : '' );
		}
		return $out;
	}
}
