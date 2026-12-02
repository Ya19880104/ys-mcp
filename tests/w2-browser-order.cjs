// YS MCP v0.2 W2：DEV 真實瀏覽器下單（dev-smoke-w2.sh 第一段與第二段之間跑）。
//
// 測試買家（tests/w2-fixture.php buyer 建的會員）從前台登入 → 商品頁選規格加入購物車 → 結帳頁填訂購人、收件人、出貨日 →
// 套用優惠券 → 選 PayUni「ATM 虛擬帳號」（DEV 的 PayUni 是測試模式，只產生測試虛擬帳號，不會扣款）→ 確認下單。
// 印出 W2_ORDER=<訂單 ID>，截圖放 OUT。只動測試買家自己的購物車與訂單。
//
//   PW_CORE=<playwright-core 目錄> CHROME=<chrome.exe> SITE=https://<DEV 站> PRODUCT_SLUG=… PRODUCT_ID=… \
//   COUPON=YSMCPTEST-W2 BUYER_LOGIN=ysmcptest_w2_buyer BUYER_PASS_FILE=<只在本機的密碼檔> OUT=<截圖目錄> node tests/w2-browser-order.cjs
//
// 選規格的按鈕值用 VARIANT_VALUES（逗號分隔，預設「紅,S」）。DRY=1 只填到套用優惠券、不下單。
'use strict';
const fs = require('fs');
const path = require('path');

const env = (k, d) => (process.env[k] && process.env[k] !== '' ? process.env[k] : d);
const need = (k) => { const v = env(k); if (!v) { console.error(`缺 ${k}`); process.exit(2); } return v; };
const { chromium } = require(path.join(need('PW_CORE')));
const SITE = need('SITE').replace(/\/$/, '');
const OUT = need('OUT');
const SLUG = need('PRODUCT_SLUG');
const PID = need('PRODUCT_ID');
const COUPON = need('COUPON');
const LOGIN = need('BUYER_LOGIN');
const PASS = fs.readFileSync(need('BUYER_PASS_FILE'), 'utf8').trim();
const VALUES = env('VARIANT_VALUES', '紅,S').split(',');
const DRY = '1' === env('DRY', '');

fs.mkdirSync(OUT, { recursive: true });
const log = (...a) => fs.appendFileSync(path.join(OUT, 'browser-order.log'), a.join(' ') + '\n');

(async () => {
	const browser = await chromium.launch({ headless: true, executablePath: need('CHROME') });
	const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 }, locale: 'zh-TW' });
	const page = await ctx.newPage();
	page.on('dialog', (d) => { log('dialog', d.message()); d.accept(); });

	// 1. 登入：頁首會員圖示打開 YS CART 的登入視窗。
	await page.goto(`${SITE}/shop/`, { waitUntil: 'networkidle', timeout: 90000 });
	await page.locator('.ys-ec-user-icon-svg').first().click();
	await page.locator('#ys-ec-login-id').waitFor({ state: 'visible', timeout: 15000 });
	await page.fill('#ys-ec-login-id', LOGIN);
	await page.fill('#ys-ec-login-password', PASS);
	await page.click('#ys-ec-login-submit');
	await page.waitForTimeout(5000);

	// 2. 商品頁選規格、加入購物車。
	await page.goto(`${SITE}/shop/${SLUG}/`, { waitUntil: 'networkidle', timeout: 90000 });
	const loggedIn = await page.evaluate(() => document.body.classList.contains('logged-in'));
	log('logged-in', String(loggedIn));
	if (!loggedIn) { throw new Error('測試買家沒有登入成功'); }
	for (const v of VALUES) {
		await page.click(`.ys-ec-variant-btn[data-value="${v}"]`);
	}
	await page.waitForTimeout(800);
	await page.locator(`button[data-product-id="${PID}"]`, { hasText: '加入購物車' }).first().click({ timeout: 15000 });
	await page.waitForTimeout(3000);

	// 3. 結帳頁。
	await page.goto(`${SITE}/checkout/`, { waitUntil: 'networkidle', timeout: 90000 });
	await page.fill('#orderer_name', 'ysmcptest 測試');
	await page.fill('#orderer_phone', '0912345678');
	await page.fill('#orderer_email', 'ysmcptest-w2-buyer@example.com');
	const ship = await page.$eval('input[name="shipping_method"]:checked', (r) => r.value).catch(() => '');
	log('shipping', ship);
	const pre = `ys-ec-recipient-${ship}-home`;
	if (await page.locator(`#${pre}-copy-orderer`).count()) {
		await page.click(`#${pre}-copy-orderer`);
		await page.selectOption(`#${pre}-city`, { label: '台北市' });
		await page.waitForTimeout(500);
		const district = await page.$$eval(`#${pre}-district option`, (os) => (os.find((o) => o.value) || {}).value);
		await page.selectOption(`#${pre}-district`, district);
		await page.fill(`#${pre}-address`, '測試路 1 號');
	}
	if (await page.locator('.ys-cart-shipping-date__trigger').count()) {
		await page.click('.ys-cart-shipping-date__trigger');
		await page.waitForTimeout(800);
		const day = await page.$eval('.ys-cart-shipping-date__cal-cell.is-available[data-date]', (e) => e.dataset.date).catch(() => '');
		if (day) {
			await page.click(`.ys-cart-shipping-date__cal-cell[data-date="${day}"]`);
			log('shipping date', day);
		}
	}
	await page.fill('#ys-ec-coupon-code', COUPON);
	await page.click('#ys-ec-apply-coupon');
	await page.waitForTimeout(3000);
	const couponMsg = await page.evaluate(() => (document.querySelector('[class*="coupon"] [class*="notice"], [class*="coupon"] [class*="message"], [class*="coupon"] .ys-ec-alert') || {}).innerText || '');
	log('coupon', couponMsg.replace(/\s+/g, ' '));
	await page.getByText('ATM 虛擬帳號', { exact: true }).first().click();
	const atm = await page.locator('input[name="payment_method"][value="ys_ec_payuni_atm"]').isChecked();
	log('atm', String(atm));
	if (!atm) { throw new Error('沒有選到 ATM 虛擬帳號'); }
	await page.waitForTimeout(1500);
	await page.screenshot({ path: path.join(OUT, 'w2-checkout.png'), fullPage: true });
	if (DRY) { await browser.close(); return; }

	// 4. 下單。
	await page.click('#ys-ec-place-order-btn');
	await page.waitForURL(/thankyou|order=/, { timeout: 60000 }).catch(() => {});
	await page.waitForTimeout(3000);
	await page.screenshot({ path: path.join(OUT, 'w2-thankyou.png'), fullPage: true });
	const m = page.url().match(/[?&]order=(\d+)/);
	log('url', page.url().replace(/key=[^&]+/, 'key=…'));
	await browser.close();
	if (!m) { throw new Error('沒有拿到訂單編號'); }
	console.log(`W2_ORDER=${m[1]}`);
})().catch((e) => { console.error(String(e && e.message ? e.message : e)); process.exit(1); });
