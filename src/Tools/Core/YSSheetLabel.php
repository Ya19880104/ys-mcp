<?php
/**
 * 看試算表：一格的字是不是密碼、金鑰、個資的「名稱」（純函式）。
 *
 * - 當欄名的那一列：字裡有「電話」「密碼」就算（YSModulePii，跟其他工具同一套；商品的「過敏原標示」「飲食建議」在那裡就不算）；「手機型號」「適用手機」講的是東西，不算。
 * - 其他列：整格就是一個名稱才算。資料列裡會有「密碼鎖行李箱」「手機殼」這種商品，不能看到字就整欄遮掉；
 *   「收件人電話（必填）」「登入密碼：」「密碼 Password」「billing_phone」才是名稱。
 *   「過敏」「飲食」「用藥」「LINE」單獨出現常是商品的分類、標籤、品牌，資料列不算（1.7.0）；「過敏史」「飲食禁忌」「LINE ID」才算。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\Modules\YSModulePii;

defined( 'ABSPATH' ) || exit;

final class YSSheetLabel {

	/** 比這個長的不會是名稱（位元組）。 */
	private const MAX_BYTES = 200;

	/** 名稱的主要部分。 */
	private const SECRET = '密碼|金鑰|密鑰|私鑰|權杖|通行碼';
	private const PII    = '身[分份]證|證號|護照|生日|出生|血型|電話|市話|手機|地址|住址|信箱|郵件|緊急聯絡|姓名|聯絡人|聯繫人|連絡人|收件人|收貨人|取件人|取貨人|訂購人|訂貨人|購買人|寄件人|付款人|持卡人|統一編號|統編|載具|卡號'
		. '|病史|過敏史|(?:食物|藥物)過敏|飲食(?:禁忌|限制|需求|習慣)|用藥(?:狀況|情形|紀錄|史|禁忌)|特殊疾病|健康狀況|身體狀況'; // 1.7.0

	/** 有「手機」「信箱」這些字，但講的是東西：手機型號、適用手機、信箱尺寸。一整格就這一個名稱才算。 */
	private const THING = '/^(?:適用[^\s\p{P}\p{S}]*|[^\s\p{P}\p{S}]+(?:型號|機型|機種|尺寸|規格|款式|類型|種類|分類|品牌|系列|顏色|材質))$/u';

	/** 個資名稱前面常加的字。 */
	private const BEFORE = '客戶|顧客|客人|會員|貴賓|收件人?|收貨人?|取件人?|取貨人?|代收人?|寄件人?|送貨|聯絡人?|聯繫人?|連絡人?|買家|買方|賣家|訂購人?|訂貨人?|購買人?|付款人?|匯款人?|持卡人|家長|監護人|學生|學員|員工|職員|公司|店家|門市|店鋪|廠商|供應商|住家|家用|家裡|住宅|室內|市內|辦公室?|行動|緊急|使用者|用戶|帳單|帳號|帳戶|運送|配送|寄送|出貨|郵寄|戶籍|通訊|居住|現居|電子|備用|其他|主要|次要|第[一二三]|負責人|承辦人|窗口|業主|業務|申請人?|報名者?|報名人|參加者|推薦人|受贈者?|旅客|乘客|入住人|病患|患者|信用卡?|發票|中文|英文|真實|完整|詳細|常用|本人|配偶|父親|母親|您的|你的|請填|登入|後台|管理員?|系統|資料庫|網站|主機|預設|的|之';

	/** 名稱後面常加的字。 */
	private const AFTER = '號碼|字號|號|日期|年月日|日|編號|條碼|帳號|代碼|名稱|資料|資訊|內容|明文|提示|確認|欄位?|值|[一二三甲乙]';

	/** 英文名稱會用到的字：每一個字都在這裡面才算（Phone case、Secret garden 不算）。 */
	private const WORDS = 'e|mail|email|phone|mobile|tel|telephone|cell|cellphone|fax|address|addr|street|zip|zipcode|postcode|postal|code|birthday|birthdate|birth|date|of|dob|blood|type|passport|ssn|id|card|line|name|firstname|lastname|fullname|realname|nickname|surname|first|last|full|real|legal|given|family|middle|nick|payer|buyer|customer|client|attendee|member|guest|contact|recipient|receiver|billing|shipping|delivery|sender|emergency|guardian|parent|student|patient|applicant|user|username|company|business|home|work|office|personal|primary|secondary|number|no|num|identity|national|tax|vat|carrier|ip|api|app|access|auth|authentication|authorization|private|public|shared|secret|key|token|password|passwd|passphrase|passcode|pass|pwd|hash|iv|salt|account|login|admin|my|your|the|new|old|current|merchant|partner|consumer|sign|signing|signature|webhook|license|activation|refresh|bearer|encryption|db|database|ftp|sftp|ssh|smtp|wifi|wp|wordpress|master|root|hint|and|or'
		. '|allergy|allergies|medical|history|condition|conditions|medication|medications|dietary|restriction|restrictions|requirement|requirements'; // 1.7.0

	/**
	 * 是哪一種名稱。
	 *
	 * @param string $text      一格的內容。
	 * @param bool   $is_header 在當欄名的那一列。
	 * @return string secret（密碼、金鑰）、pii（個資）、self（不是名稱，但這一格本身就是 Email 或手機號碼）或空字串。
	 */
	public static function kind( string $text, bool $is_header ): string {
		$kind = $is_header ? YSModulePii::comment_kind( $text ) : '';
		$kind = 'pii' === $kind && 1 === preg_match( self::THING, trim( $text ) ) ? '' : $kind;
		$kind = '' === $kind ? self::name( $text ) : $kind; // 當欄名的那一列也看：資料列認得的，欄名列不能漏。
		return '' === $kind && self::is_contact( $text ) ? 'self' : $kind;
	}

	/**
	 * 整格就是 Email 或台灣手機號碼。
	 *
	 * @param string $text 內容。
	 */
	public static function is_contact( string $text ): bool {
		return strlen( $text ) <= 320 && 1 === preg_match( '/^\s*(?:[^\s@]+@[^\s@]+\.[^\s@]+|(?:\+?886[-\s]?|0)9\d{2}[-\s]?\d{3}[-\s]?\d{3})\s*$/', $text );
	}

	/**
	 * 整格就是一個名稱。
	 *
	 * @param string $text 一格的內容。
	 */
	private static function name( string $text ): string {
		if ( strlen( $text ) > self::MAX_BYTES ) {
			return '';
		}
		$text = mb_convert_kana( $text, 'as' ); // 全形英數、括號、空白 → 半形。
		$text = (string) preg_replace( '/[(\[【〔「].*?[)\]】〕」]/u', ' ', $text );       // 「電話（必填）」。
		$text = (string) preg_replace( '/^[\s\p{P}\p{S}\d]+|[\s\p{P}\p{S}\d]+$/u', '', $text ); // 「* 密碼：」「電話 2」。
		$pii  = '';
		foreach ( (array) preg_split( '/[\/、|,;&＋+\n]+/u', $text, -1, PREG_SPLIT_NO_EMPTY ) as $part ) { // 「電話/手機」。
			$kind = self::part( (string) $part );
			if ( 'secret' === $kind ) {
				return $kind;
			}
			$pii = '' === $pii ? $kind : $pii;
		}
		return $pii;
	}

	/**
	 * 一個名稱：中文與英文分開看（「密碼 Password」「會員 Email」）。
	 *
	 * @param string $part 文字。
	 */
	private static function part( string $part ): string {
		$latin = trim( (string) preg_replace( '/[^\x20-\x7E]+/', ' ', $part ) );
		$han   = (string) preg_replace( '/[\x20-\x7E\s]+/u', '', $part );
		if ( 1 === preg_match( '/^.{0,12}(?:' . self::SECRET . ')(?:' . self::AFTER . ')?$/u', $han ) ) {
			return 'secret';
		}
		$snake = strtolower( (string) preg_replace( [ '/(?<=[a-z0-9])(?=[A-Z])/', '/[^A-Za-z0-9]+/' ], '_', $latin ) );
		$plain = 1 === preg_match( '/^(?:(?:' . self::WORDS . ')\d*(?:_|$))*$/', $snake );
		$extra = 1 === preg_match( '/^(?:' . self::BEFORE . ')*$/u', $han ); // 中文只有「會員」「登入」這種字。
		if ( $extra && '' !== $snake && YSSecretMasker::is_secret_name( $snake ) && ( $plain || 1 === preg_match( '/^[A-Za-z][A-Za-z0-9]*(?:_[A-Za-z0-9]+)+$|^[a-z]+(?:[A-Z][a-z0-9]*)+$/', $latin ) ) ) {
			return 'secret';
		}
		if ( ! $plain ) {
			return '';
		}
		if ( 1 === preg_match( '/^(?:' . self::BEFORE . ')*(?:暱稱|名字|代號|使用者|用戶)?(?:' . self::AFTER . ')?$/u', $han ) && YSModulePii::is_line_account( $part ) ) {
			return 'pii'; // 1.7.0：「LINE 帳號」「家長 LINE 暱稱」。
		}
		return 1 === preg_match( '/^(?:' . self::BEFORE . ')*(?:' . self::PII . ')(?:' . self::AFTER . ')?$/u', $han ) || ( $extra && '' !== $snake && YSModulePii::is_pii_name( $snake ) ) ? 'pii' : '';
	}
}
