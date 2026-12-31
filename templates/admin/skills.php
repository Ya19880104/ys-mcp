<?php
/**
 * 後台：SKILLS（0.3.0-beta.1，唯讀）
 *
 * 列出三層來源資料夾、各 skill（採用中或被蓋掉）、.json 區塊範例、檔案錯誤。只顯示、不提供編輯；改內容請直接改檔案。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Tools\Skills\YSSkillParser;
use YangSheep\MCP\Tools\Skills\YSSkillRepository;

defined( 'ABSPATH' ) || exit;

if ( ! empty( $ys_mcp['failed'] ) ) : ?>
	<div class="ys-admin-note ys-admin-note--error"><p><?php esc_html_e( '讀取 SKILLS 時發生錯誤，詳細原因寫在 PHP 錯誤記錄。', 'ys-mcp' ); ?></p></div>
	<?php
	return;
endif;

$ys_mcp_layers   = YSSkillRepository::layer_labels();
$ys_mcp_skills   = (array) ( $ys_mcp['skills'] ?? [] );
$ys_mcp_examples = (array) ( $ys_mcp['examples'] ?? [] );
$ys_mcp_errors   = (array) ( $ys_mcp['errors'] ?? [] );
$ys_mcp_folders  = (array) ( $ys_mcp['folders'] ?? [] );
$ys_mcp_active   = count( array_filter( $ys_mcp_skills, static fn( array $s ): bool => empty( $s['shadowed'] ) ) );
// 「適用」欄（0.3.0-beta.8，1440 寬實測：一份 skill 的 7 個區塊名各折成 2 行以上、整格 16 行）：
// 每類一列，每個值一個不換行的小標籤（.ys-mcp-tag，可以整列換行）；每類最多顯示前 3 個，其餘收在「+N」（title 列完整清單，點開看其餘）。
// 命名空間（/ 前面）在同一類有 2 個以上、或名稱超過 24 字時只寫一次（.ys-mcp-applies__ns），標籤寫 / 後面、title 放完整名稱：
// 1440 寬實測，完整名稱（約 35 字）不換行時適用欄最窄就是最長的名稱（約 320px），說明欄被擠到約 190px、長說明 9 行。
// 0.3.0-beta.10（1440 寬實測，一份 skill 的列高 180px）：適用欄只拿到最寬標籤的寬度（product-sticky-bar），後面放不下「+4」，
// 「+4」自己一列。有「+N」時把最後一個標籤和「+N」包在 .ys-mcp-applies__tail，兩個一起換行，不會留「+N」單獨一列（展開時 CSS 拆掉外框）。
// 回傳已跳脫的 HTML。
$ys_mcp_applies  = static function ( $applies ): string {
	$labels = [
		'blocks'     => __( '區塊', 'ys-mcp' ),
		'post_types' => __( '內容類型', 'ys-mcp' ),
		'abilities'  => __( '工具', 'ys-mcp' ),
		'packs'      => __( '工具包', 'ys-mcp' ),
	];
	$show   = 3;
	$rows   = [];
	foreach ( (array) $applies as $key => $values ) {
		$values = array_values( array_map( 'strval', (array) $values ) );
		if ( [] === $values ) {
			continue;
		}
		$ns_of = static function ( string $value ): string {
			$pos = strpos( $value, '/' );
			return false === $pos || 0 === $pos || strlen( $value ) - 1 === $pos ? '' : substr( $value, 0, $pos + 1 );
		};
		$ns_n  = array_count_values( array_filter( array_map( $ns_of, $values ), 'strlen' ) );
		// 回傳一段一段的 HTML（命名空間、標籤各一段），最後一段一定是標籤。
		$chips = static function ( array $list ) use ( $ns_of, $ns_n ): array {
			$parts = [];
			$prev  = '';
			foreach ( $list as $value ) {
				$ns    = $ns_of( $value );
				$split = '' !== $ns && ( ( $ns_n[ $ns ] ?? 0 ) >= 2 || mb_strlen( $value ) > 24 );
				if ( $split && $ns !== $prev ) {
					$parts[] = '<span class="ys-mcp-applies__ns">' . esc_html( $ns ) . '</span>';
				}
				$prev    = $split ? $ns : '';
				$parts[] = '<code class="ys-mcp-tag" title="' . esc_attr( $value ) . '">' . esc_html( $split ? substr( $value, strlen( $ns ) ) : $value ) . '</code>';
			}
			return $parts;
		};
		$label = (string) ( $labels[ $key ] ?? $key );
		$shown = $chips( array_slice( $values, 0, $show ) );
		$rest  = array_slice( $values, $show );
		if ( [] !== $rest ) {
			$more    = '<details class="ys-mcp-applies__more"><summary class="ysca-badge ysca-badge--neutral" title="'
				. esc_attr( sprintf( /* translators: 1: 種類（區塊、工具…） 2: 數量 */ __( '%1$s完整清單（%2$s 個）：', 'ys-mcp' ), $label, number_format_i18n( count( $values ) ) ) . "\n" . implode( "\n", $values ) ) . '" aria-label="'
				. esc_attr( sprintf( /* translators: 1: 數量 2: 種類（區塊、工具…） */ __( '另外 %1$s 個%2$s，展開看完整清單', 'ys-mcp' ), number_format_i18n( count( $rest ) ), $label ) ) . '">+' . count( $rest ) . '</summary>'
				. '<span class="ys-mcp-applies__rest">' . implode( '', $chips( $rest ) ) . '</span></details>';
			$last    = (string) array_pop( $shown );
			$shown[] = '<span class="ys-mcp-applies__tail">' . $last . $more . '</span>';
		}
		$rows[] = '<div class="ys-mcp-applies__row"><span class="ys-mcp-applies__label">' . esc_html( $label ) . '</span>' . implode( '', $shown ) . '</div>';
	}
	return [] === $rows ? esc_html( __( '整站通用', 'ys-mcp' ) ) : '<div class="ys-mcp-applies">' . implode( '', $rows ) . '</div>';
};
// 路徑逐段跳脫，在 / 後面放 <wbr>：表格窄時只在斜線處換行，不從檔名中間斷開。
$ys_mcp_path = static function ( $path ): string {
	return implode( '/<wbr>', array_map( 'esc_html', explode( '/', (string) $path ) ) );
};
// 來源欄（0.3.0-beta.5）：只顯示該層根資料夾後面的相對路徑（例 acme-design-rules.md、examples/hero-slider.json），
// 完整相對路徑放在 title；根資料夾取「來源資料夾」表最長的相符者（子站資料夾 sites/<ID> 比站台根資料夾長，先比）。
$ys_mcp_roots = array_values( array_filter( array_map( static fn( $f ): string => rtrim( (string) ( $f['label'] ?? '' ), '/' ), $ys_mcp_folders ), static fn( string $l ): bool => '' !== $l ) );
usort( $ys_mcp_roots, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
$ys_mcp_short  = static function ( $source ) use ( $ys_mcp_roots ): string {
	$source = (string) $source;
	foreach ( $ys_mcp_roots as $ys_mcp_root ) {
		if ( 0 === strpos( $source, $ys_mcp_root . '/' ) && strlen( $source ) > strlen( $ys_mcp_root ) + 1 ) {
			return substr( $source, strlen( $ys_mcp_root ) + 1 );
		}
	}
	return $source;
};
$ys_mcp_source = static function ( $source ) use ( $ys_mcp_short, $ys_mcp_path ): string {
	$source = (string) $source;
	return '<code class="ys-mcp-code-path" title="' . esc_attr( $source ) . '">' . $ys_mcp_path( $ys_mcp_short( $source ) ) . '</code>';
};
// 來源欄依內容（0.3.0-beta.10，1440 寬實測）：一張 skills 表顯示的來源都在 30 個字寬以內時，表格加 ys-mcp-src-fit，
// 路徑不換行、來源欄只拿最長路徑的寬度（實測最長 25 字約 219px；18em 是 280px），省下的寬度給說明欄與適用欄。
// 有更長的路徑時照 0.3.0-beta.7 的 18em（在 / 後面換行）。全形字算 2 個字寬；沒有 mb_strwidth 時用位元組數（中文偏寬，只會退回 18em）。
$ys_mcp_src_fit = static function ( array $rows ) use ( $ys_mcp_short ): bool {
	foreach ( $rows as $row ) {
		$short = $ys_mcp_short( $row['source'] ?? '' );
		if ( ( function_exists( 'mb_strwidth' ) ? mb_strwidth( $short, 'UTF-8' ) : strlen( $short ) ) > 30 ) {
			return false;
		}
	}
	return true;
};
?>
<div class="ysca-kpi-grid ys-mcp-kpis">
	<div class="ysca-kpi-card"><div class="ysca-kpi-card__label"><?php esc_html_e( '採用中的 skills', 'ys-mcp' ); ?></div><div class="ysca-kpi-card__value"><?php echo esc_html( number_format_i18n( $ys_mcp_active ) ); ?></div></div>
	<div class="ysca-kpi-card"><div class="ysca-kpi-card__label"><?php esc_html_e( '被蓋掉的版本', 'ys-mcp' ); ?></div><div class="ysca-kpi-card__value"><?php echo esc_html( number_format_i18n( count( $ys_mcp_skills ) - $ys_mcp_active ) ); ?></div></div>
	<div class="ysca-kpi-card"><div class="ysca-kpi-card__label"><?php esc_html_e( '區塊範例（.json）', 'ys-mcp' ); ?></div><div class="ysca-kpi-card__value"><?php echo esc_html( number_format_i18n( count( $ys_mcp_examples ) ) ); ?></div></div>
	<div class="ysca-kpi-card"><div class="ysca-kpi-card__label"><?php esc_html_e( '檔案錯誤', 'ys-mcp' ); ?></div><div class="ysca-kpi-card__value"><?php echo esc_html( number_format_i18n( count( $ys_mcp_errors ) ) ); ?></div></div>
</div>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( 'SKILLS 是什麼', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '寫給 AI 的說明檔。AI 連線時會先看到整站通用的說明清單，用 skill-get 讀全文；用到相關區塊或工具包時，工具回應會附 related_skills。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body ys-admin-stack">
		<div class="ys-admin-note ys-admin-note--info">
			<ul class="ys-mcp-notes">
				<li><?php echo YSAdminUi::html( __( '<strong>站台層</strong>：<code>wp-content/ys-mcp-skills/</code>（多站的子站另外讀 <code>sites/&lt;站台 ID&gt;/</code>，優先於根資料夾）。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
				<li><?php echo YSAdminUi::html( __( '<strong>模組層</strong>：每個啟用中的外掛與主題根目錄的 <code>ys-mcp-skills/</code>。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
				<li><?php echo YSAdminUi::html( __( '<strong>共用層</strong>：YS MCP 內附的指引。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
				<li><?php esc_html_e( '同名時 站台 ＞ 模組 ＞ 共用，被蓋掉的版本仍列在下面、標「被蓋掉」。', 'ys-mcp' ); ?></li>
				<li><?php echo YSAdminUi::html( __( '這一頁只顯示、不能編輯；要改請直接改檔案（格式見外掛的 <code>docs/skills-spec.md</code>）。檔案內容不要放密碼或金鑰：有連線權限的 AI 都讀得到（像金鑰的字串會遮蔽，但不保證全抓到）。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
			</ul>
		</div>
	</div>
</section>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '來源資料夾', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '每個資料夾最多 50 個檔、單檔 200 KB、合計 1 MB；只往下讀一層子資料夾，符號連結不跟隨。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<div class="ys-admin-table-frame">
			<table class="ysca-table ys-admin-table--compact">
				<thead>
					<tr>
						<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '層', 'ys-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( '資料夾', 'ys-mcp' ); ?></th>
						<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '狀態', 'ys-mcp' ); ?></th>
						<th scope="col" class="ys-mcp-nowrap"><?php echo esc_html( YSAdminUi::pick( __( '檔案|數量', 'ys-mcp' ) ) ); ?></th>
						<th scope="col" class="ys-mcp-nowrap">skills</th>
						<th scope="col" class="ys-mcp-nowrap"><?php echo esc_html( YSAdminUi::pick( __( '範例|數量', 'ys-mcp' ) ) ); ?></th>
						<th scope="col" class="ys-mcp-nowrap"><?php echo esc_html( YSAdminUi::pick( __( '錯誤|數量', 'ys-mcp' ) ) ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $ys_mcp_folders as $ys_mcp_folder ) : ?>
					<tr>
						<td><?php echo esc_html( $ys_mcp_layers[ $ys_mcp_folder['layer'] ] ?? $ys_mcp_folder['layer'] ); ?></td>
						<td><code class="ys-mcp-code-path"><?php echo $ys_mcp_path( (string) $ys_mcp_folder['label'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 每段已 esc_html ?></code></td>
						<td>
							<?php if ( empty( $ys_mcp_folder['exists'] ) ) : ?>
								<span class="ysca-badge ysca-badge--neutral"><?php esc_html_e( '還沒建立', 'ys-mcp' ); ?></span>
							<?php elseif ( (int) $ys_mcp_folder['errors'] > 0 ) : ?>
								<span class="ysca-badge ysca-badge--warning"><?php esc_html_e( '有錯誤', 'ys-mcp' ); ?></span>
							<?php else : ?>
								<span class="ysca-badge ysca-badge--success"><?php esc_html_e( '正常', 'ys-mcp' ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( sprintf( /* translators: 1: 檔案數 2: 大小 */ __( '%1$s ／ %2$s', 'ys-mcp' ), number_format_i18n( (int) $ys_mcp_folder['files'] ), size_format( (int) $ys_mcp_folder['bytes'] ) ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (int) $ys_mcp_folder['skills'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (int) $ys_mcp_folder['examples'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (int) $ys_mcp_folder['errors'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<p class="ysca-field__hint"><?php echo YSAdminUi::html( YSAdminUi::sentences( [ __( '模組層只列出有 <code>ys-mcp-skills/</code> 資料夾的外掛與主題。', 'ys-mcp' ), ! empty( $ys_mcp['built_at'] ) ? sprintf( /* translators: %s: 時間 */ __( '索引建立時間：%s（檔案有改時重新整理這一頁就會更新）。', 'ys-mcp' ), esc_html( YSAdminMenu::local_time( gmdate( 'Y-m-d H:i:s', (int) $ys_mcp['built_at'] ) ) ) ) : '' ] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
	</div>
</section>

<?php foreach ( $ys_mcp_layers as $ys_mcp_layer => $ys_mcp_layer_label ) : ?>
	<?php $ys_mcp_rows = array_values( array_filter( $ys_mcp_skills, static fn( array $s ): bool => $ys_mcp_layer === $s['layer'] ) ); ?>
	<section class="ysca-card">
		<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php echo esc_html( sprintf( /* translators: %s: 層（站台、模組、共用） */ __( '%s層 SKILLS', 'ys-mcp' ), $ys_mcp_layer_label ) ); ?></h3><p class="ysca-card__sub"><?php echo esc_html( sprintf( /* translators: %s: 數量 */ __( '%s 個；依 order、名稱排序。', 'ys-mcp' ), number_format_i18n( count( $ys_mcp_rows ) ) ) ); ?></p></div></div>
		<div class="ysca-card__body">
			<?php if ( [] === $ys_mcp_rows ) : ?>
				<p class="ysca-field__hint"><?php esc_html_e( '這一層目前沒有 skill。', 'ys-mcp' ); ?></p>
			<?php else : ?>
				<div class="ys-admin-table-frame">
					<table class="ysca-table ys-admin-table--compact<?php echo $ys_mcp_src_fit( $ys_mcp_rows ) ? ' ys-mcp-src-fit' : ''; ?>">
						<thead>
							<tr>
								<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '名稱', 'ys-mcp' ); ?></th>
								<th scope="col" class="ys-mcp-col-desc"><?php esc_html_e( '說明', 'ys-mcp' ); ?></th>
								<th scope="col" class="ys-mcp-nowrap ys-mcp-col-applies"><?php esc_html_e( '適用', 'ys-mcp' ); ?></th>
								<?php // 0.3.0-beta.6：站台層與模組層的來源欄給寬度（約 30 字一行）；共用層是內附指引、檔名都短，不給。 ?>
								<th scope="col"<?php echo 'shared' === $ys_mcp_layer ? '' : ' class="ys-mcp-col-source"'; ?>><?php echo esc_html( YSAdminUi::pick( __( '來源|提供', 'ys-mcp' ) ) ); ?></th>
								<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '狀態', 'ys-mcp' ); ?></th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ( $ys_mcp_rows as $ys_mcp_row ) : ?>
							<tr>
								<td><code class="ys-mcp-nowrap"><?php echo esc_html( (string) $ys_mcp_row['name'] ); ?></code></td>
								<td><?php echo esc_html( (string) $ys_mcp_row['description'] ); ?></td>
								<td><?php echo $ys_mcp_applies( $ys_mcp_row['applies_to'] ?? [] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 值用 esc_html、title 用 esc_attr ?></td>
								<td><?php echo $ys_mcp_source( $ys_mcp_row['source'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- title 用 esc_attr、每段已 esc_html ?></td>
								<td>
									<?php if ( empty( $ys_mcp_row['shadowed'] ) ) : ?>
										<span class="ysca-badge ysca-badge--success"><?php esc_html_e( '採用', 'ys-mcp' ); ?></span>
									<?php else : ?>
										<span class="ysca-badge ysca-badge--neutral"><?php esc_html_e( '被蓋掉', 'ys-mcp' ); ?></span>
										<br><small><?php echo esc_html( sprintf( /* translators: %s: 蓋掉它的檔案 */ __( '由 %s', 'ys-mcp' ), (string) ( $ys_mcp_row['shadowed_by'] ?? '' ) ) ); ?></small>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</div>
	</section>
<?php endforeach; ?>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '區塊範例（.json）', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '站上沒有這個區塊（或版型）的實例時，module-block-example 會先給這些範例（source=skill）。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp_examples ) : ?>
			<p class="ysca-field__hint"><?php esc_html_e( '目前沒有區塊範例。', 'ys-mcp' ); ?></p>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( '區塊', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '標題', 'ys-mcp' ); ?></th>
							<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '版型', 'ys-mcp' ); ?></th>
							<th scope="col"><?php echo esc_html( YSAdminUi::pick( __( '來源|提供', 'ys-mcp' ) ) ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $ys_mcp_examples as $ys_mcp_example ) : ?>
						<tr>
							<td><code class="ys-mcp-code-path"><?php echo $ys_mcp_path( (string) $ys_mcp_example['block'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 每段已 esc_html ?></code></td>
							<td><?php echo esc_html( (string) $ys_mcp_example['title'] ); ?><?php if ( '' !== (string) ( $ys_mcp_example['description'] ?? '' ) ) : ?><br><small><?php echo esc_html( (string) $ys_mcp_example['description'] ); ?></small><?php endif; ?></td>
							<td><?php echo esc_html( '' !== (string) ( $ys_mcp_example['kind'] ?? '' ) ? (string) $ys_mcp_example['kind'] : '—' ); ?></td>
							<td><?php echo $ys_mcp_source( $ys_mcp_example['source'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- title 用 esc_attr、每段已 esc_html ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</div>
</section>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '檔案錯誤', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '有錯的檔案不會被採用（.json 裡壞掉的範例逐個略過，好的照收）。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp_errors ) : ?>
			<div class="ys-admin-note ys-admin-note--success"><p><?php esc_html_e( '沒有錯誤。', 'ys-mcp' ); ?></p></div>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( '檔案', 'ys-mcp' ); ?></th>
							<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '問題', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '說明', 'ys-mcp' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $ys_mcp_errors as $ys_mcp_error ) : ?>
						<tr>
							<td><code class="ys-mcp-code-path"><?php echo $ys_mcp_path( (string) $ys_mcp_error['source'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 每段已 esc_html ?></code></td>
							<td><span class="ysca-badge <?php echo esc_attr( 'duplicate_name' === $ys_mcp_error['code'] ? 'ysca-badge--info' : 'ysca-badge--warning' ); ?>"><?php echo esc_html( (string) $ys_mcp_error['code'] ); ?></span><br><small><?php echo esc_html( YSSkillParser::error_labels()[ $ys_mcp_error['code'] ] ?? '' ); ?></small></td>
							<td><?php echo esc_html( (string) $ys_mcp_error['message'] ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</div>
</section>
