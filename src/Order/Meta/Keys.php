<?php

declare( strict_types=1 );

namespace Moksafowo\Order\Meta;

defined( 'ABSPATH' ) || exit;

final class Keys {

	public const RENEWAL_CHARGE_SENT         = '_moksafowo_renewal_charge_sent'; // 續扣已送出、還沒處理完 {no, at}.
	public const SHIPMENT_STATUS_PASSED      = '_moksafowo_shipment_status_passed'; // 物流通知帶訂單走過的狀態 {of: 物流單號識別碼, list}.
	public const SHIPMENT_PENDING            = '_moksafowo_shipment_pending'; // 已送出、結果不明的物流單 {物流商: {no, at}}.
	public const SHIPPING_CVS_STORE_ID       = '_moksafowo_shipping_cvs_store_id';
	public const SHIPPING_CVS_STORE_NAME     = '_moksafowo_shipping_cvs_store_name';
	public const SHIPPING_CVS_STORE_ADDRESS  = '_moksafowo_shipping_cvs_store_address';
	public const SHIPPING_CVS_STORE_PROVIDER = '_moksafowo_shipping_cvs_store_provider';
	public const SHIPPING_LABEL_NUMBER       = '_moksafowo_shipping_label_number';
	public const SHIPPING_LABEL_PROVIDER     = '_moksafowo_shipping_label_provider';
	public const SHIPPING_LABEL_PRINTED_AT   = '_moksafowo_shipping_label_printed_at';
	public const SHIPPING_LAST_ERROR         = '_moksafowo_shipping_last_error';  // { provider, message, time }，建單成功即刪除.

	public const INVOICE_TYPE               = '_moksafowo_invoice_type';            // b2c_carrier|b2c_donate|b2b|paper.
	public const INVOICE_BUYER_UBN          = '_moksafowo_invoice_buyer_ubn';
	public const INVOICE_BUYER_NAME         = '_moksafowo_invoice_buyer_name';
	public const INVOICE_CARRIER_TYPE       = '_moksafowo_invoice_carrier_type';
	public const INVOICE_CARRIER_NUM        = '_moksafowo_invoice_carrier_num';
	public const INVOICE_LOVE_CODE          = '_moksafowo_invoice_love_code';
	public const INVOICE_PROVIDER           = '_moksafowo_invoice_provider';        // ecpay|ezpay|paynow.
	public const INVOICE_BUYER_ORDER        = '_moksafowo_invoice_buyer_order';     // 續扣單的買受人資料只有舊外掛記得時，存在哪一張訂單.
	public const INVOICE_ISSUE_PENDING      = '_moksafowo_invoice_issue_pending';   // 已送出、結果不明的開票 {ref, provider, no, amount, at}.
	public const INVOICE_LAST_ERROR         = '_moksafowo_invoice_last_error';      // { provider, message, time }，開立成功即刪除.
	public const LEGACY_INVOICE_VOIDED_AT   = '_moksafowo_legacy_invoice_voided_at';   // 舊外掛開的發票由 Moksa 作廢的時間（舊外掛的 meta 不改）.
	public const LEGACY_INVOICE_VOID_REASON = '_moksafowo_legacy_invoice_void_reason';
	public const INVOICE_EXTERNAL           = '_moksafowo_invoice_external';           // 外部系統（例如 ERP、POS）已開票的標記，值是給人看的文字或號碼；有值就不開票，也不作廢折讓.
	public const LEGACY_INVOICE_DATE        = '_moksafowo_legacy_invoice_date';        // 舊外掛沒存開立日期時，Moksa 從備註或綠界查到的日期（Y-m-d H:i:s）.
	public const LEGACY_ALLOWANCE_PENDING   = '_moksafowo_legacy_invoice_allowance_pending'; // 對舊發票已送出、結果不明的折讓 {ref, amount, refund_id}.
	public const LEGACY_INVOICE_ALLOWANCES  = '_moksafowo_legacy_invoice_allowances';  // Moksa 對舊發票開的折讓 [{no, amount, voided}].

	// 退款紀錄（掛在 WC 退款物件 shop_order_refund 上）.
	public const REFUND_STATE         = '_moksafowo_refund_state';          // gateway_done|manual_done|gateway_unknown.
	public const REFUND_INVOICE_STATE = '_moksafowo_refund_invoice_state';  // none|todo_void|todo_allowance|todo_manual|done|failed|skipped.
	public const REFUND_INVOICE_REF   = '_moksafowo_refund_invoice_ref';    // 作廢時間或折讓金額說明.
	public const REFUND_INVOICE_ERROR = '_moksafowo_refund_invoice_error';  // 最後一次發票失敗原因.
	public const REFUND_INVOICE_TRIES = '_moksafowo_refund_invoice_tries';
	public const REFUND_AUDIT         = '_moksafowo_refund_audit';          // [{ step, user, time, source, ip_hash, result }].
	// 訂單上：
	public const REFUND_OPEN            = '_moksafowo_refund_open';           // 有待處理（結果未知／發票待處理或失敗）就是 yes.
	public const REFUND_UNKNOWN         = '_moksafowo_refund_unknown';        // 金流結果未知的退款 [{ amount, time, user, message }]，處理前擋新的退款.
	public const REFUND_FLOW            = '_moksafowo_refund_flow';           // 這張單有退款走過新流程（舊的狀態觸發作廢就不再動它）.
	public const REFUND_ALLOWANCE_SUM   = '_moksafowo_refund_allowance_sum';  // 因退款開的折讓累計（ezPay 只記最後一筆時用）.
	public const PCHOMEPAY_REFUND_RETRY = '_moksafowo_pchomepay_refund_retry_'; // 前綴＋「已退_金額」：明確失敗次數（換新退款編號用）.

	// 取號類付款資訊信已寄出（防 IPN 重送重寄）.
	public const PAYMENT_INFO_EMAIL_SENT = '_moksafowo_payment_info_email_sent';

	// 已出貨信：sent＝寄過；legacy＝從舊外掛狀態轉來、不寄。有值就不再寄.
	public const SHIPPED_EMAIL_SENT = '_moksafowo_shipped_email_sent';

	public const ECPAY_TRADE_NO          = '_moksafowo_ecpay_trade_no';
	public const ECPAY_MERCHANT_TRADE_NO = '_moksafowo_ecpay_merchant_trade_no';
	public const ECPAY_PAYMENT_TYPE      = '_moksafowo_ecpay_payment_type';
	public const ECPAY_RTN_CODE          = '_moksafowo_ecpay_rtn_code';
	public const ECPAY_PAYMENT_DATE      = '_moksafowo_ecpay_payment_date';
	public const ECPAY_CARD_LAST4        = '_moksafowo_ecpay_card_last4';
	public const ECPAY_BIND_CARD_ID      = '_moksafowo_ecpay_bind_card_id';      // 站內付 2.0 綁定信用卡代碼（訂閱續扣用）.
	public const ECPAY_BIND_MEMBER_ID    = '_moksafowo_ecpay_bind_member_id';    // 綁卡時的 MerchantMemberID（續扣必須相同）.
	public const ECPAY_BIND_DECLINED     = '_moksafowo_ecpay_bind_declined';     // 這張綁定卡扣款被拒的時間；官方規定不可再授權同一 BindCardID.
	public const ECPAY_BIND_MTN_HISTORY  = '_moksafowo_ecpay_bind_mtn_history';  // 綁卡付款頁送出過的 MerchantTradeNo（舊分頁完成付款時對得回訂單）.
	// 顧客自行換卡（存在訂閱上；不在續扣憑證清單，不會被帶到續訂單）。
	public const ECPAY_CHANGE_UNTIL  = '_moksafowo_ecpay_change_until';   // 換卡頁有效期限（時間戳）；過期就要重新從「變更付款方式」開始.
	public const ECPAY_CHANGE_MEMBER = '_moksafowo_ecpay_change_member';  // 換卡用的 MerchantMemberID（綁卡成功前不動續扣憑證）.
	public const ECPAY_CHANGE_MTNS   = '_moksafowo_ecpay_change_mtns';    // 換卡送出過的 MerchantTradeNo.
	public const ECPAY_CHANGE_DONE   = '_moksafowo_ecpay_change_done';    // 已處理完的換卡 MerchantTradeNo（冪等）.
	public const ECPAY_CHANGE_FORMS  = '_moksafowo_ecpay_change_forms';   // 這次換卡期限內開過幾次卡號表單（上限，防重新整理一直產生交易編號）.
	// 取號類付款資訊（ATM／超商代碼／條碼）.
	public const ECPAY_ATM_BANK_CODE              = '_moksafowo_ecpay_atm_bank_code';
	public const ECPAY_ATM_V_ACCOUNT              = '_moksafowo_ecpay_atm_v_account';
	public const ECPAY_ATM_EXPIRE_DATE            = '_moksafowo_ecpay_atm_expire_date';
	public const ECPAY_CVS_PAYMENT_NO             = '_moksafowo_ecpay_cvs_payment_no';
	public const ECPAY_CVS_EXPIRE_DATE            = '_moksafowo_ecpay_cvs_expire_date';
	public const ECPAY_BARCODE_1                  = '_moksafowo_ecpay_barcode_1';
	public const ECPAY_BARCODE_2                  = '_moksafowo_ecpay_barcode_2';
	public const ECPAY_BARCODE_3                  = '_moksafowo_ecpay_barcode_3';
	public const ECPAY_BARCODE_EXPIRE_DATE        = '_moksafowo_ecpay_barcode_expire_date';
	public const ECPAY_LOGISTIC_RECORDS           = '_moksafowo_ecpay_logistic_records';
	public const ECPAY_LOGISTIC_ID                = '_moksafowo_ecpay_logistic_id';
	public const ECPAY_LOGISTIC_TYPE              = '_moksafowo_ecpay_logistic_type';
	public const ECPAY_LOGISTIC_SUBTYPE           = '_moksafowo_ecpay_logistic_subtype';
	public const ECPAY_LOGISTIC_MERCHANT_TRADE_NO = '_moksafowo_ecpay_logistic_merchant_trade_no';
	public const ECPAY_LOGISTIC_RTN_CODE          = '_moksafowo_ecpay_logistic_rtn_code';
	public const ECPAY_LOGISTIC_RTN_MSG           = '_moksafowo_ecpay_logistic_rtn_msg';
	public const ECPAY_LOGISTIC_CVS_PAYMENT_NO    = '_moksafowo_ecpay_logistic_cvs_payment_no';
	public const ECPAY_LOGISTIC_CVS_VALIDATION_NO = '_moksafowo_ecpay_logistic_cvs_validation_no';
	public const ECPAY_LOGISTIC_BOOKING_NOTE      = '_moksafowo_ecpay_logistic_booking_note';
	public const ECPAY_LOGISTIC_CREATED_AT        = '_moksafowo_ecpay_logistic_created_at';
	public const ECPAY_INVOICE_NUMBER             = '_moksafowo_ecpay_invoice_number';
	public const ECPAY_INVOICE_RANDOM             = '_moksafowo_ecpay_invoice_random';
	public const ECPAY_INVOICE_RELATE_NUMBER      = '_moksafowo_ecpay_invoice_relate_number';
	public const ECPAY_INVOICE_ISSUED_AT          = '_moksafowo_ecpay_invoice_issued_at';
	public const ECPAY_INVOICE_INVALID_AT         = '_moksafowo_ecpay_invoice_invalid_at';
	public const ECPAY_INVOICE_INVALID_REASON     = '_moksafowo_ecpay_invoice_invalid_reason';
	public const ECPAY_INVOICE_ALLOWANCE_NO       = '_moksafowo_ecpay_invoice_allowance_no';
	public const ECPAY_INVOICE_ALLOWANCE_AMT      = '_moksafowo_ecpay_invoice_allowance_amt';
	public const ECPAY_INVOICE_ALLOWANCES         = '_moksafowo_ecpay_invoice_allowances'; // 折讓清單 [{no, amount, voided}].
	public const ECPAY_ALLOWANCE_PENDING          = '_moksafowo_ecpay_invoice_allowance_pending'; // 已送出、結果不明的折讓 {ref, amount, refund_id}.
	public const ECPAY_INVOICE_TAX_TYPE           = '_moksafowo_ecpay_invoice_tax_type';
	public const ECPAY_INVOICE_DELAY_DAYS         = '_moksafowo_ecpay_invoice_delay_days';
	public const ECPAY_INVOICE_SCHEDULED_AT       = '_moksafowo_ecpay_invoice_scheduled_at';

	public const NEWEBPAY_TRADE_NO          = '_moksafowo_newebpay_trade_no';
	public const NEWEBPAY_MERCHANT_ORDER_NO = '_moksafowo_newebpay_merchant_order_no';
	public const NEWEBPAY_MTN_HISTORY       = '_moksafowo_newebpay_mtn_history'; // 每次送出的 MerchantOrderNo（舊代碼的通知也查得到）.
	public const NEWEBPAY_PAID_AMT          = '_moksafowo_newebpay_paid_amt';    // 藍新回報的實付金額.
	public const NEWEBPAY_PAID_MTN          = '_moksafowo_newebpay_paid_mtn';    // 付款成功那筆的 MerchantOrderNo（重付時不一定是最後送出的）.
	public const NEWEBPAY_NOTICE_NOTED      = '_moksafowo_newebpay_notice_noted'; // 已寫過備註的藍新通知.
	public const NEWEBPAY_PAYMENT_TYPE      = '_moksafowo_newebpay_payment_type';
	public const NEWEBPAY_PAY_TIME          = '_moksafowo_newebpay_pay_time';
	public const NEWEBPAY_CARD_LAST4        = '_moksafowo_newebpay_card_last4';
	public const NEWEBPAY_BNPL_SETTLED_AT   = '_moksafowo_newebpay_bnpl_settled_at'; // AFTEE 請款時間.
	public const NEWEBPAY_PERIOD_NO         = '_moksafowo_newebpay_period_no';         // 定期定額委託單號（PeriodNo）.
	public const NEWEBPAY_PERIOD_ORDER_NO   = '_moksafowo_newebpay_period_order_no';   // 建立委託時的 MerOrderNo（改委託狀態要帶）.
	public const NEWEBPAY_PERIOD_TRADE_NOS  = '_moksafowo_newebpay_period_trade_nos';  // 已建續訂單的每期 TradeNo（通知去重）.
	public const NEWEBPAY_PERIOD_ENDED      = '_moksafowo_newebpay_period_ended';      // 委託已終止或期數扣完的時間（之後不能再啟用）.
	public const NEWEBPAY_PERIOD_SUSPENDED  = '_moksafowo_newebpay_period_suspended';  // 由本外掛暫停委託的時間（恢復時才需要送 restart）.
	public const NEWEBPAY_PERIOD_NEXT_TS    = '_moksafowo_newebpay_period_next_ts';    // WPSubscription 訂閱：藍新下一期扣款日（timestamp）.
	public const NEWEBPAY_PERIOD_FOREIGN    = '_moksafowo_newebpay_period_foreign';    // 已終止過的重複委託單號（導回與幕後通知都會送，只處理一次）.
	public const NEWEBPAY_PERIOD_UPFRONT    = '_moksafowo_newebpay_period_upfront';    // 首張訂單先用一般刷卡收開辦費＋首期，委託從下一期開始扣（訂單與訂閱都記）.
	public const NEWEBPAY_PERIOD_SETUP      = '_moksafowo_newebpay_period_setup';      // 補建委託用的單號與產生時間「單號|timestamp」（一段時間內重用，藍新會擋重複建立）.

	public const NEWEBPAY_ATM_BANK_CODE       = '_moksafowo_newebpay_atm_bank_code';
	public const NEWEBPAY_ATM_CODE_NO         = '_moksafowo_newebpay_atm_code_no';
	public const NEWEBPAY_ATM_EXPIRE_DATE     = '_moksafowo_newebpay_atm_expire_date';
	public const NEWEBPAY_CVS_CODE_NO         = '_moksafowo_newebpay_cvs_code_no';
	public const NEWEBPAY_CVS_EXPIRE_DATE     = '_moksafowo_newebpay_cvs_expire_date';
	public const NEWEBPAY_BARCODE_1           = '_moksafowo_newebpay_barcode_1';
	public const NEWEBPAY_BARCODE_2           = '_moksafowo_newebpay_barcode_2';
	public const NEWEBPAY_BARCODE_3           = '_moksafowo_newebpay_barcode_3';
	public const NEWEBPAY_BARCODE_EXPIRE_DATE = '_moksafowo_newebpay_barcode_expire_date';

	public const NEWEBPAY_SHIPPING_LGS_NO            = '_moksafowo_newebpay_shipping_lgs_no';     // NewebPay LgsNo (物流單號).
	public const NEWEBPAY_SHIPPING_LGS_TYPE          = '_moksafowo_newebpay_shipping_lgs_type';   // CVS LgsType: B2C / C2C.
	public const NEWEBPAY_SHIPPING_STORE_ID          = '_moksafowo_newebpay_shipping_store_id';   // 顧客選擇的門市代碼.
	public const NEWEBPAY_SHIPPING_STORE_NAME        = '_moksafowo_newebpay_shipping_store_name'; // 門市名稱.
	public const NEWEBPAY_SHIPPING_STORE_ADDR        = '_moksafowo_newebpay_shipping_store_addr'; // 門市地址.
	public const NEWEBPAY_SHIPPING_STATUS            = '_moksafowo_newebpay_shipping_status';     // 物流狀態 (新建單 / 已取貨 / 退貨等).
	public const NEWEBPAY_SHIPPING_MERCHANT_ORDER_NO = '_moksafowo_newebpay_shipping_merchant_order_no';
	public const NEWEBPAY_SHIPPING_SHIP_TYPE         = '_moksafowo_newebpay_shipping_ship_type';
	public const NEWEBPAY_SHIPPING_TRADE_TYPE        = '_moksafowo_newebpay_shipping_trade_type';

	public const SMILEPAY_SMSEID       = '_moksafowo_smilepay_smseid';
	public const SMILEPAY_PAYMENT_TYPE = '_moksafowo_smilepay_payment_type';
	public const SMILEPAY_PAY_DATE     = '_moksafowo_smilepay_pay_date';

	public const SMILEPAY_PAY_ZG           = '_moksafowo_smilepay_pay_zg';           // Pay_zg 代碼: 1/2/3/4/6/11.
	public const SMILEPAY_PAY_GATEWAY      = '_moksafowo_smilepay_pay_gateway';      // 送單的本外掛 gateway id.
	public const SMILEPAY_PAY_SMILEPAY_NO  = '_moksafowo_smilepay_pay_smilepay_no';  // SmilePay 金流追蹤碼 (SmilePayNO / Smseid).
	public const SMILEPAY_PAY_ATM_BANK_NO  = '_moksafowo_smilepay_pay_atm_bank_no';  // 虛擬帳號銀行代碼.
	public const SMILEPAY_PAY_ATM_NO       = '_moksafowo_smilepay_pay_atm_no';       // 虛擬帳號.
	public const SMILEPAY_PAY_IBON_NO      = '_moksafowo_smilepay_pay_ibon_no';      // ibon 繳費代碼.
	public const SMILEPAY_PAY_FAMI_NO      = '_moksafowo_smilepay_pay_fami_no';      // FamiPort 繳費代碼.
	public const SMILEPAY_PAY_BARCODE_1    = '_moksafowo_smilepay_pay_barcode_1';
	public const SMILEPAY_PAY_BARCODE_2    = '_moksafowo_smilepay_pay_barcode_2';
	public const SMILEPAY_PAY_BARCODE_3    = '_moksafowo_smilepay_pay_barcode_3';
	public const SMILEPAY_PAY_AMOUNT       = '_moksafowo_smilepay_pay_amount';       // SmilePay 回報金額.
	public const SMILEPAY_CALLBACK_KEYED   = '_moksafowo_smilepay_callback_keyed';   // 回呼網址已帶訂單專屬 key.
	public const SMILEPAY_MID_FAILS        = '_moksafowo_smilepay_mid_fails';        // Mid_smilepay 驗證失敗次數.
	public const SMILEPAY_CARD_SWITCH_NOTE = '_moksafowo_smilepay_card_switch_note'; // 取號後改刷卡的提醒備註已寫過.
	public const SMILEPAY_PAY_END_DATE     = '_moksafowo_smilepay_pay_end_date';     // 繳費期限.
	public const SMILEPAY_PAY_INSTALLMENT  = '_moksafowo_smilepay_pay_installment';  // 信用卡分期期數.
	public const SMILEPAY_PAY_PAID_AT      = '_moksafowo_smilepay_pay_paid_at';      // 入帳時間 (roturl 回報).
	public const SMILEPAY_PAY_INFO_HTML    = '_moksafowo_smilepay_pay_info_html';    // thankyou / email 顯示用付款資訊 HTML.
	public const SMILEPAY_PAY_SUCCESS_TEXT = '_moksafowo_smilepay_pay_success_text'; // 商家自訂下單成功訊息.

	public const SMILEPAY_SHIPPING_NO         = '_moksafowo_smilepay_shipping_no';          // SmilePay 物流訂單號 (建單回傳的 SmilePayNo / 訂單編號).
	public const SMILEPAY_SHIPPING_TYPE       = '_moksafowo_smilepay_shipping_type';        // CVS 子類: 711C2C / FAMIC2C / 711B2C / FAMIB2C / TCAT.
	public const SMILEPAY_SHIPPING_LGS_TYPE   = '_moksafowo_smilepay_shipping_lgs_type';    // C2C / B2C.
	public const SMILEPAY_SHIPPING_STORE_ID   = '_moksafowo_smilepay_shipping_store_id';    // 顧客選擇的門市代號.
	public const SMILEPAY_SHIPPING_STORE_NAME = '_moksafowo_smilepay_shipping_store_name';  // 門市名稱.
	public const SMILEPAY_SHIPPING_STORE_ADDR = '_moksafowo_smilepay_shipping_store_addr';  // 門市地址.
	public const SMILEPAY_SHIPPING_TRACK_NO   = '_moksafowo_smilepay_shipping_track_no';    // 黑貓追蹤號 (TCAT TrackNo).
	public const SMILEPAY_SHIPPING_STATUS     = '_moksafowo_smilepay_shipping_status';      // 物流狀態 (送貨中 / 已抵店 / 已取件 / 退回等).
	public const SMILEPAY_SHIPPING_PAY_NO     = '_moksafowo_smilepay_shipping_pay_no';      // CVS 取貨付款編號 (B2C / 貨到付款用).
	public const SMILEPAY_SHIPPING_SERIALS    = '_moksafowo_smilepay_shipping_serials'; // 已取號、託運單結果不明的黑貓序號 {溫層: 序號}.
	public const SMILEPAY_SHIPPING_RECORDS    = '_moksafowo_smilepay_shipping_records';
	public const SMILEPAY_SHIPPING_SENT_ADDR  = '_moksafowo_smilepay_shipping_sent_addr';   // 單溫層黑貓取號時送出的收件地址.
	public const SMILEPAY_SHIPPING_SENT_AMT   = '_moksafowo_smilepay_shipping_sent_amount'; // 取號時送出的金額（多溫層記在 RECORDS 各件的 amount）.
	public const SMILEPAY_SHIPPING_KEYED      = '_moksafowo_smilepay_shipping_keyed';     // 物流回呼網址帶每單簽章 key（舊單沒有）.

	public const ITEM_TEMP = '_moksafowo_item_temp'; // 訂單品項：結帳當下的商品溫層 1 常溫、2 冷藏、3 冷凍.

	public const ITEM_CART_KEY       = '_moksafowo_item_cart_key'; // 訂單品項：結帳時的購物車品項鍵，對照下面那一筆.
	public const SHIPPING_LINE_ITEMS = '_moksafowo_shipping_line_items'; // 運送項目：拆成多包時，這一包的 [ 購物車品項鍵 => 件數 ].

	public const KTJ_BLN         = '_moksafowo_ktj_bln';          // 嘉里大榮託運單號：常溫 11 碼、低溫 10 碼.
	public const KTJ_TEMPERATURE = '_moksafowo_ktj_temperature';  // 1 常溫、2 冷藏、3 冷凍（同 KTJ Temperature）.
	public const KTJ_STATUS      = '_moksafowo_ktj_status';       // created／voided.
	public const KTJ_CREATED_AT  = '_moksafowo_ktj_created_at';   // 開單時間，UTC ISO 8601.
	public const KTJ_SHIP_DATE   = '_moksafowo_ktj_ship_date';    // 出貨日 yyyyMMdd.
	public const KTJ_CON         = '_moksafowo_ktj_con';          // 出貨單號.
	public const KTJ_PIECES      = '_moksafowo_ktj_pieces';       // 件數.
	public const KTJ_SOURCE      = '_moksafowo_ktj_source';       // external（外部系統回寫）／local（本站開單）.
	public const KTJ_TRACKING    = '_moksafowo_ktj_tracking';     // 最新貨況 { code, text, type, station, time, checked_at, final }.
	public const KTJ_HISTORY     = '_moksafowo_ktj_history';      // 作廢過的單號 [ { bln, temperature, voided_at } ].
	public const KTJ_OPEN        = '_moksafowo_ktj_open';         // 還要查貨況就是 1；送達、作廢即刪除.
	public const KTJ_PAYLOAD     = '_moksafowo_ktj_payload';      // 本站開單送出的託運資料（標籤、修改沿用）.
	public const KTJ_RETURNS     = '_moksafowo_ktj_returns';      // 退貨取件 [ { bln, pieces, requested_at } ].
	public const KTJ_UNCERTAIN   = '_moksafowo_ktj_uncertain';    // 送出後沒收到回應的單號 [ { bln, kind, at, input, row } ]，確認後可登記回訂單.

	public const SF_WAYBILL    = '_moksafowo_sf_waybill';     // 順豐運單號（sfWaybillNo）.
	public const SF_ORDER_NO   = '_moksafowo_sf_order_no';    // 送給順豐的 customerOrderNo；建單時算一次，重新送出沿用.
	public const SF_STATUS     = '_moksafowo_sf_status';      // pending（送出後結果不確定）／created／voided.
	public const SF_CREATED_AT = '_moksafowo_sf_created_at';  // 建單時間，UTC ISO 8601.
	public const SF_LABEL_URL  = '_moksafowo_sf_label_url';   // 建單回傳的面單網址（可能過期）.
	public const SF_PAYLOAD    = '_moksafowo_sf_payload';     // 建單時的代收、保價金額 { cod, insured }.
	public const SF_TRACKING   = '_moksafowo_sf_tracking';    // 最新路由 { status, code, text, station, time, received_at }.
	public const SF_ROUTE_IDS  = '_moksafowo_sf_route_ids';   // 處理過的推送 trackUniqueId（去重，只留最近幾十筆）.
	public const SF_HISTORY    = '_moksafowo_sf_history';     // 作廢過的運單 [ { waybill, order_no, voided_at } ].
	public const SF_PRINT_REQ  = '_moksafowo_sf_print_req';   // 非同步列印 { id, waybill, at, polled_at }（UNIX 秒）.

	public const LINEPAY_TRANSACTION_ID        = '_moksafowo_linepay_transaction_id';
	public const LINEPAY_ORDER_ID              = '_moksafowo_linepay_order_id';            // Merchant order id we sent to LINE Pay.
	public const LINEPAY_CONFIRMED             = '_moksafowo_linepay_confirmed';           // Mutex flag set BEFORE confirm API call.
	public const LINEPAY_PAYMENT_STATUS        = '_moksafowo_linepay_payment_status';      // authorized|captured|failed|cancelled|expired.
	public const LINEPAY_PAYMENT_URL_WEB       = '_moksafowo_linepay_payment_url_web';     // Browser redirect URL from /v3/payments/request.
	public const LINEPAY_PAYMENT_URL_APP       = '_moksafowo_linepay_payment_url_app';     // App link URL from /v3/payments/request.
	public const LINEPAY_PAY_TYPE              = '_moksafowo_linepay_pay_type';            // NORMAL|PREAPPROVED.
	public const LINEPAY_AUTHORIZATION_AMOUNT  = '_moksafowo_linepay_authorization_amount';
	public const LINEPAY_AUTHORIZED_AT         = '_moksafowo_linepay_authorized_at';       // ISO-8601.
	public const LINEPAY_REGKEY                = '_moksafowo_linepay_regkey';              // PREAPPROVED token for subscriptions.
	public const LINEPAY_RENEWAL_ATTEMPT       = '_moksafowo_linepay_renewal_attempt';     // 續扣送出次數（orderId 後綴，重試不重複）.
	public const LINEPAY_RESERVED_TXN_ID       = '_moksafowo_linepay_reserved_transaction_id';
	public const LINEPAY_BALANCED_AMOUNT       = '_moksafowo_linepay_transaction_balanced_amount';
	public const LINEPAY_RESERVED_AMOUNT       = '_moksafowo_linepay_reserved_amount';          // 送出付款時的金額，確認付款時比對。
	public const LINEPAY_SENT_TXNS             = '_moksafowo_linepay_sent_transactions';        // 這張單取過的交易編號 => 金額。
	public const LINEPAY_CLOSED_TXNS           = '_moksafowo_linepay_closed_transactions';      // 已收款、退款或取消授權後又重新取號的交易：order 訂單 ID、txns 交易編號。不再確認。
	public const LINEPAY_UNCLEAR_TXN           = '_moksafowo_linepay_unclear_transaction';      // 已送出確認、還不知道有沒有扣款的交易編號。
	public const LINEPAY_CAPTURE               = '_moksafowo_linepay_capture';                  // yes=直接請款，no=只授權。
	public const LINEPAY_REFUND_TRANSACTION_ID = '_moksafowo_linepay_refund_transaction_id';
	public const LINEPAY_LAST_ERROR_CODE       = '_moksafowo_linepay_last_error_code';

	// PAYUNi: must match PaymentResponse::save_payuni_order_data().
	public const PAYUNI_ORDER_NO        = '_moksafowo_payuni_order_no';        // MerTradeNo we send to PAYUNi
	public const PAYUNI_TRADE_NO        = '_moksafowo_payuni_trade_no';        // UNi internal trade no
	public const PAYUNI_STATUS          = '_moksafowo_payuni_status';          // SUCESS|OK
	public const PAYUNI_MESSAGE         = '_moksafowo_payuni_message';
	public const PAYUNI_TRADE_STATUS    = '_moksafowo_payuni_trade_status';    // 0..3
	public const PAYUNI_RECORDED_TRADES = '_moksafowo_payuni_recorded_trades'; // 這張單記過的付款成功交易：order 訂單 ID、trades 交易編號 => 金額和入帳當時已有的退款單
	public const PAYUNI_TRADE_AMOUNT    = '_moksafowo_payuni_trade_amount';
	public const PAYUNI_PAYMENT_TYPE    = '_moksafowo_payuni_payment_type';    // 1..9
	public const PAYUNI_PAID_AT         = '_moksafowo_payuni_paid_at';         // TradeFinishTime
	public const PAYUNI_PLUGIN_VERSION  = '_moksafowo_payuni_plugin_version';
	public const PAYUNI_ORDER_SERIAL_NO = '_moksafowo_payuni_order_serial_no'; // 重發 MerTradeNo 的尾碼計數

	public const PAYUNI_CREDIT_RESCODE     = '_moksafowo_payuni_credit_rescode';     // ResCode (授權碼)
	public const PAYUNI_CREDIT_RESCODE_MSG = '_moksafowo_payuni_credit_rescode_msg';
	public const PAYUNI_CREDIT_AUTH_TYPE   = '_moksafowo_payuni_credit_authtype';    // 1=一次 2=分期 3=記憶卡
	public const PAYUNI_CREDIT_CARD4NO     = '_moksafowo_payuni_credit_card4no';     // 卡末四碼
	public const PAYUNI_CREDIT_AUTH_DAY    = '_moksafowo_payuni_credit_authday';
	public const PAYUNI_CREDIT_AUTH_TIME   = '_moksafowo_payuni_credit_authtime';
	public const PAYUNI_CREDIT_AUTH_CODE   = '_moksafowo_payuni_credit_authcode';    // AuthCode (銀行授權碼，跟 ResCode 不同)
	public const PAYUNI_CREDIT_INST        = '_moksafowo_payuni_credit_cardinst';    // 分期期數
	public const PAYUNI_CREDIT_FIRST_AMT   = '_moksafowo_payuni_credit_firstamt';
	public const PAYUNI_CREDIT_EACH_AMT    = '_moksafowo_payuni_credit_eachamt';
	public const PAYUNI_CREDIT_BANK        = '_moksafowo_payuni_credit_bank';        // 發卡行
	public const PAYUNI_CREDIT_LOCATION    = '_moksafowo_payuni_credit_location';    // 海外卡 Y/N
	public const PAYUNI_CREDIT_ECI         = '_moksafowo_payuni_credit_eci';         // 3D secure ECI
	public const PAYUNI_CREDIT_RED_AMT     = '_moksafowo_payuni_credit_red_amt';     // 紅利折抵金額
	public const PAYUNI_CREDIT_RED_NO      = '_moksafowo_payuni_credit_red_no';      // 紅利序號
	public const PAYUNI_CREDIT_TOKEN_ID    = '_moksafowo_payuni_credit_token_id';    // 信用卡記憶 token
	public const PAYUNI_CREDIT_TOKEN_LIFE  = '_moksafowo_payuni_credit_token_life';
	public const PAYUNI_EMBED              = '_moksafowo_payuni_embed';              // yes＝卡號在結帳頁輸入（免跳轉）
	public const PAYUNI_EMBED_CREDIT_TOKEN = '_moksafowo_payuni_embed_credit_token'; // 免跳轉約定信用卡的付款人識別碼（查回 CreditHash 用）

	public const PAYUNI_ATM_PAYNO      = '_moksafowo_payuni_atm_payno';
	public const PAYUNI_ATM_BANKTYPE   = '_moksafowo_payuni_atm_banktype';
	public const PAYUNI_ATM_PAYTIME    = '_moksafowo_payuni_atm_paytime';
	public const PAYUNI_ATM_ACCOUNT5NO = '_moksafowo_payuni_atm_account5no';
	public const PAYUNI_ATM_PAYSET     = '_moksafowo_payuni_atm_payset';   // 1=一次 2=重覆
	public const PAYUNI_ATM_EXPIREDATE = '_moksafowo_payuni_atm_expiredate';

	public const PAYUNI_CVS_PAYNO      = '_moksafowo_payuni_cvs_payno';
	public const PAYUNI_CVS_STORE      = '_moksafowo_payuni_cvs_store';    // 7-11/FAMI/HILIFE/OK
	public const PAYUNI_CVS_EXPIREDATE = '_moksafowo_payuni_cvs_expiredate';

	public const PAYUNI_AFTEE_PAYNO   = '_moksafowo_payuni_aftee_payno';
	public const PAYUNI_AFTEE_PAYTIME = '_moksafowo_payuni_aftee_paytime';

	public const PAYUNI_LINEPAY_PAYNO = '_moksafowo_payuni_linepay_payno';

	public const PAYUNI_REFUND_NO   = '_moksafowo_payuni_refund_no';
	public const PAYUNI_REFUND_AMT  = '_moksafowo_payuni_refund_amt';
	public const PAYUNI_REFUND_TIME = '_moksafowo_payuni_refund_time';

	public const PAYUNI_CLOSE_STATUS = '_moksafowo_payuni_close_status';
	public const PAYUNI_CLOSE_TIME   = '_moksafowo_payuni_close_time';
	public const PAYUNI_CLOSE_AUTH   = '_moksafowo_payuni_close_auth';   // BankSettleAuth

	public const PAYUNI_SHIPPING_RECORDS   = '_moksafowo_payuni_shipping_records';
	public const PAYUNI_RETURNS            = '_moksafowo_payuni_returns';           // 退貨紀錄陣列（7-11 退貨便、黑貓退貨）
	public const PAYUNI_RETURN_REF         = '_moksafowo_payuni_return_ref';        // 每筆退貨一列，給貨態通知反查訂單
	public const PAYUNI_SHIPPING_SNO       = '_moksafowo_payuni_shipping_sno';      // PayuniShipping fork OrderMeta::ShipNo 對應
	public const PAYUNI_SHIPPING_SHIP_TYPE = '_moksafowo_payuni_shipping_ship_type'; // PayuniShipping OrderMeta::ShipType 對應（1=7-11、2=黑貓）
	public const PAYUNI_SHIPPING_TRADE_NO  = '_moksafowo_payuni_shipping_trade_no'; // PayuniShipping fork OrderMeta::ShipTradeNo 對應

	public const PAYUNI_EINVOICE_NO     = '_moksafowo_payuni_einvoice_no';
	public const PAYUNI_EINVOICE_AMT    = '_moksafowo_payuni_einvoice_amt';
	public const PAYUNI_EINVOICE_TIME   = '_moksafowo_payuni_einvoice_time';
	public const PAYUNI_EINVOICE_TYPE   = '_moksafowo_payuni_einvoice_type';   // C0401|C0501
	public const PAYUNI_EINVOICE_INFO   = '_moksafowo_payuni_einvoice_info';
	public const PAYUNI_EINVOICE_STATUS = '_moksafowo_payuni_einvoice_status'; // 1|2|5

	public const PAYUNI_EINVOICE_REQUESTED = '_moksafowo_payuni_einvoice_requested'; // 付款已請 PAYUNi 開票、還沒收到結果 {at, noted, failed}；first 是首期的發票類別，要店家自己開，asked 是已經請店家開了.
	public const PAYUNI_EINVOICE_NOTICES   = '_moksafowo_payuni_einvoice_notices'; // 處理過的發票通知 [ 付款單號|發票號碼|狀態 ].
	public const PAYUNI_EINVOICE_TOLD      = '_moksafowo_payuni_einvoice_told'; // 首期訂單：續扣時已經在備註說過的發票類別.
	public const PAYUNI_EINVOICE_EXTRA     = '_moksafowo_payuni_einvoice_extra'; // PAYUNi 多開的發票 { 號碼: 通知內容 }.

	public const PAYNOW_ORDER_NO         = '_moksafowo_paynow_order_no';     // 商家送出的 OrderNo.
	public const PAYNOW_BUYSAFE_NO       = '_moksafowo_paynow_buysafe_no';
	public const PAYNOW_PAY_TYPE         = '_moksafowo_paynow_pay_type';     // 01..11.
	public const PAYNOW_CODE_TYPE        = '_moksafowo_paynow_code_type';    // 0..2 when PayType=05.
	public const PAYNOW_TRAN_STATUS      = '_moksafowo_paynow_tran_status';  // S|F.
	public const PAYNOW_CARD_LAST4       = '_moksafowo_paynow_card_last4';
	public const PAYNOW_CARD_FOREIGN     = '_moksafowo_paynow_card_foreign';
	public const PAYNOW_INSTALLMENT      = '_moksafowo_paynow_installment';
	public const PAYNOW_ATM_NO           = '_moksafowo_paynow_atm_no';
	public const PAYNOW_ATM_BANK_CODE    = '_moksafowo_paynow_atm_bank_code';
	public const PAYNOW_ATM_BRANCH_CODE  = '_moksafowo_paynow_atm_branch_code';
	public const PAYNOW_ATM_DUE_DATE     = '_moksafowo_paynow_atm_due_date';
	public const PAYNOW_BARCODE_1        = '_moksafowo_paynow_barcode_1';
	public const PAYNOW_BARCODE_2        = '_moksafowo_paynow_barcode_2';
	public const PAYNOW_BARCODE_3        = '_moksafowo_paynow_barcode_3';
	public const PAYNOW_BARCODE_DUE_DATE = '_moksafowo_paynow_barcode_due_date';
	public const PAYNOW_IBON_NO          = '_moksafowo_paynow_ibon_no';
	public const PAYNOW_FAMIPORT_NO      = '_moksafowo_paynow_famiport_no';
	public const PAYNOW_ICASH_NO         = '_moksafowo_paynow_icash_no';
	public const PAYNOW_ICASH_PAY_URL    = '_moksafowo_paynow_icash_pay_url';
	public const PAYNOW_CODE_DUE_DATE    = '_moksafowo_paynow_code_due_date'; // 代碼繳費 DueDate.
	public const PAYNOW_NEW_DATE         = '_moksafowo_paynow_new_date';
	public const PAYNOW_ERR_DESC         = '_moksafowo_paynow_err_desc';
	public const PAYNOW_NOTE             = '_moksafowo_paynow_note';

	public const AMEGO_INVOICE_NUMBER         = '_moksafowo_amego_invoice_number';
	public const AMEGO_INVOICE_ORDER_ID       = '_moksafowo_amego_invoice_order_id';
	public const AMEGO_INVOICE_ISSUED_AT      = '_moksafowo_amego_invoice_issued_at';
	public const AMEGO_INVOICE_RANDOM_NUM     = '_moksafowo_amego_invoice_random_num';
	public const AMEGO_INVOICE_BARCODE        = '_moksafowo_amego_invoice_barcode';
	public const AMEGO_INVOICE_QRCODE_L       = '_moksafowo_amego_invoice_qrcode_l';
	public const AMEGO_INVOICE_QRCODE_R       = '_moksafowo_amego_invoice_qrcode_r';
	public const AMEGO_INVOICE_INVALID_AT     = '_moksafowo_amego_invoice_invalid_at';
	public const AMEGO_INVOICE_INVALID_REASON = '_moksafowo_amego_invoice_invalid_reason';
	public const AMEGO_INVOICE_SCHEDULED_AT   = '_moksafowo_amego_invoice_scheduled_at';
	public const AMEGO_INVOICE_STATUS         = '_moksafowo_amego_invoice_status';
	public const AMEGO_INVOICE_ALLOWANCE_NO   = '_moksafowo_amego_invoice_allowance_no';
	public const AMEGO_INVOICE_ALLOWANCE_AMT  = '_moksafowo_amego_invoice_allowance_amt';
	public const AMEGO_INVOICE_ALLOWANCES     = '_moksafowo_amego_invoice_allowances'; // 折讓清單 [{no, amount, voided}].
	public const AMEGO_ALLOWANCE_PENDING      = '_moksafowo_amego_invoice_allowance_pending'; // 已送出、結果不明的折讓 {ref, no, amount, refund_id}.

	public const EZPAY_INVOICE_ALLOWANCE_NO  = '_moksafowo_ezpay_invoice_allowance_no';
	public const EZPAY_INVOICE_ALLOWANCE_AMT = '_moksafowo_ezpay_invoice_allowance_amt';
	public const EZPAY_INVOICE_ALLOWANCES    = '_moksafowo_ezpay_invoice_allowances'; // 折讓清單 [{no, amount}]，ezPay 沒有作廢折讓.
	public const EZPAY_ALLOWANCE_PENDING     = '_moksafowo_ezpay_invoice_allowance_pending'; // 已送出、結果不明的折讓 {ref, amount, refund_id}.

	public const PAYNOW_INVOICE_NUMBER         = '_moksafowo_paynow_invoice_number';
	public const PAYNOW_INVOICE_ORDER_NO       = '_moksafowo_paynow_invoice_order_no';      // 送 API 的 orderno
	public const PAYNOW_INVOICE_ISSUED_AT      = '_moksafowo_paynow_invoice_issued_at';
	public const PAYNOW_INVOICE_INVALID_AT     = '_moksafowo_paynow_invoice_invalid_at';
	public const PAYNOW_INVOICE_INVALID_REASON = '_moksafowo_paynow_invoice_invalid_reason';
	public const PAYNOW_INVOICE_SCHEDULED_AT   = '_moksafowo_paynow_invoice_scheduled_at';
	public const PAYNOW_INVOICE_STATUS         = '_moksafowo_paynow_invoice_status';        // S | F | other API return code

	public const PCHOMEPAY_ORDER_ID        = '_moksafowo_pchomepay_order_id';
	public const PCHOMEPAY_PAY_TYPE        = '_moksafowo_pchomepay_pay_type';
	public const PCHOMEPAY_PAYMENT_URL     = '_moksafowo_pchomepay_payment_url';
	public const PCHOMEPAY_STATUS          = '_moksafowo_pchomepay_status';        // S|W|F.
	public const PCHOMEPAY_STATUS_CODE     = '_moksafowo_pchomepay_status_code';
	public const PCHOMEPAY_TRADE_AMOUNT    = '_moksafowo_pchomepay_trade_amount';
	public const PCHOMEPAY_PLATFORM_AMOUNT = '_moksafowo_pchomepay_platform_amount';
	public const PCHOMEPAY_PP_FEE          = '_moksafowo_pchomepay_pp_fee';
	public const PCHOMEPAY_PAY_DATE        = '_moksafowo_pchomepay_pay_date';
	public const PCHOMEPAY_CARD_LAST4      = '_moksafowo_pchomepay_card_last4';
	public const PCHOMEPAY_INSTALLMENT     = '_moksafowo_pchomepay_installment';     // 信用卡分期期數（1＝一次付清）.
	public const PCHOMEPAY_CARD_NO_TOKEN   = '_moksafowo_pchomepay_card_no_token';
	public const PCHOMEPAY_VIRTUAL_ACCOUNT = '_moksafowo_pchomepay_virtual_account';
	public const PCHOMEPAY_BANK_CODE       = '_moksafowo_pchomepay_bank_code';
	public const PCHOMEPAY_BARCODE_1       = '_moksafowo_pchomepay_barcode_1';
	public const PCHOMEPAY_BARCODE_2       = '_moksafowo_pchomepay_barcode_2';
	public const PCHOMEPAY_BARCODE_3       = '_moksafowo_pchomepay_barcode_3';
	public const PCHOMEPAY_PINCODE         = '_moksafowo_pchomepay_pincode';
	public const PCHOMEPAY_EXPIRE_DATE     = '_moksafowo_pchomepay_expire_date';
	public const PCHOMEPAY_LOGISTIC_ID     = '_moksafowo_pchomepay_logistic_id';
	public const PCHOMEPAY_LOGISTIC_STATUS = '_moksafowo_pchomepay_logistic_status';
	public const PCHOMEPAY_NOTED           = '_moksafowo_pchomepay_noted'; // 已寫過備註的通知，逗號分隔.
	public const PCHOMEPAY_PRINT_NO        = '_moksafowo_pchomepay_print_no';
	public const PCHOMEPAY_PRINT_URL       = '_moksafowo_pchomepay_print_url';

	public const SLP_SESSION_ID          = '_moksafowo_slp_session_id';          // 父層 hosted-checkout session id.
	public const SLP_TRADE_ORDER_ID      = '_moksafowo_slp_trade_order_id';      // 子層交易 id（退款操作對象）.
	public const SLP_SESSION_URL         = '_moksafowo_slp_session_url';         // session/create 回傳的跳轉 URL.
	public const SLP_REFERENCE_ID        = '_moksafowo_slp_reference_id';        // 我方送出的 referenceId（冪等對應）.
	public const SLP_SENT_REFS           = '_moksafowo_slp_sent_refs';           // 每次送出的 referenceId（array，最多 20）.
	public const SLP_REFUND_REFS         = '_moksafowo_slp_refund_refs';         // 每次送出退款的 referenceOrderId（array，最多 20）.
	public const SLP_STATUS              = '_moksafowo_slp_status';              // CREATED|PROCESSING|SUCCEEDED|FAILED|EXPIRED|CANCELLED|PENDING_REFUND|REFUNDED.
	public const SLP_SUB_STATUS          = '_moksafowo_slp_sub_status';          // 細部原因（3DS pending / issuer decline 等）.
	public const SLP_PAYMENT_METHOD      = '_moksafowo_slp_payment_method';      // 實際成交付款方式.
	public const SLP_REFUND_ORDER_ID     = '_moksafowo_slp_refund_order_id';     // refund/create 回傳的 refundOrderId.
	public const SLP_CARD_BRAND          = '_moksafowo_slp_card_brand';          // 卡別（Visa 等）.
	public const SLP_CARD_LAST4          = '_moksafowo_slp_card_last4';          // 卡號末四碼.
	public const SLP_PROCESSED_EVENT_IDS = '_moksafowo_slp_processed_event_ids'; // webhook event.id 去重清單（array）.
	public const SLP_CUSTOMER_ID         = '_moksafowo_slp_customer_id';         // SLP 會員 ID（快捷付款／定期扣款的 paymentCustomerId）.
	public const SLP_INSTRUMENT_ID       = '_moksafowo_slp_instrument_id';       // 綁定的付款工具 ID（定期扣款用）.
	// 顧客自行換卡（存在訂閱上；不在續扣憑證清單，不會被帶到續訂單）。
	public const SLP_CHANGE_UNTIL  = '_moksafowo_slp_change_until'; // 換卡頁有效期限（時間戳）.
	public const SLP_CHANGE_REFS   = '_moksafowo_slp_change_refs';  // 換卡送出過的 referenceOrderId.
	public const SLP_CHANGE_DONE   = '_moksafowo_slp_change_done';  // 已處理完的換卡 referenceOrderId（冪等；成功、失敗都算）.
	public const SLP_CHANGE_OK     = '_moksafowo_slp_change_ok';    // 最後一次換卡成功的 referenceOrderId（回到訂閱頁時顯示結果用）.
	public const SLP_CHANGE_TRADES = '_moksafowo_slp_change_trades'; // 換卡 referenceOrderId => tradeOrderId（webhook 沒到時主動查）.

	public const EZPAY_INVOICE_TRANS_NO  = '_moksafowo_ezpay_invoice_trans_no';
	public const EZPAY_INVOICE_NUMBER    = '_moksafowo_ezpay_invoice_number';
	public const EZPAY_RANDOM_NUM        = '_moksafowo_ezpay_random_num';
	public const EZPAY_CREATE_TIME       = '_moksafowo_ezpay_create_time';
	public const EZPAY_BARCODE           = '_moksafowo_ezpay_barcode';
	public const EZPAY_QRCODE_L          = '_moksafowo_ezpay_qrcode_l';
	public const EZPAY_QRCODE_R          = '_moksafowo_ezpay_qrcode_r';
	public const EZPAY_CATEGORY          = '_moksafowo_ezpay_category';            // B2B|B2C.
	public const EZPAY_TAX_TYPE          = '_moksafowo_ezpay_tax_type';
	public const EZPAY_STATUS            = '_moksafowo_ezpay_status';              // 1|0|3 issue mode.
	public const EZPAY_UPLOAD_STATUS     = '_moksafowo_ezpay_upload_status';       // synced from cron.
	public const EZPAY_INVALID_REASON    = '_moksafowo_ezpay_invalid_reason';
	public const EZPAY_INVALID_AT        = '_moksafowo_ezpay_invalid_at';
	public const EZPAY_ALLOWANCE_NO      = '_moksafowo_ezpay_allowance_no';
	public const EZPAY_ALLOWANCE_AMT     = '_moksafowo_ezpay_allowance_amt';
	public const EZPAY_MERCHANT_ORDER_NO = '_moksafowo_ezpay_merchant_order_no'; // 送 API 的 MerchantOrderNo
	public const EZPAY_SCHEDULED_AT      = '_moksafowo_ezpay_scheduled_at';      // 延後開立排程時間（buffer dedupe）

	public const SMILEPAY_INVOICE_NUMBER         = '_moksafowo_smilepay_invoice_number';
	public const SMILEPAY_INVOICE_RANDOM         = '_moksafowo_smilepay_invoice_random';
	public const SMILEPAY_INVOICE_DATE           = '_moksafowo_smilepay_invoice_date';
	public const SMILEPAY_INVOICE_ORDER_ID       = '_moksafowo_smilepay_invoice_order_id';   // 送 API 的 orderid
	public const SMILEPAY_INVOICE_INVALID_AT     = '_moksafowo_smilepay_invoice_invalid_at';
	public const SMILEPAY_INVOICE_INVALID_REASON = '_moksafowo_smilepay_invoice_invalid_reason';
	public const SMILEPAY_INVOICE_SCHEDULED_AT   = '_moksafowo_smilepay_invoice_scheduled_at';
	public const SMILEPAY_INVOICE_ALLOWANCE_NO   = '_moksafowo_smilepay_invoice_allowance_no';
	public const SMILEPAY_INVOICE_ALLOWANCE_AMT  = '_moksafowo_smilepay_invoice_allowance_amt';
	public const SMILEPAY_INVOICE_ALLOWANCES     = '_moksafowo_smilepay_invoice_allowances'; // 折讓清單 [{no, amount, untaxed, date, voided}].
	public const SMILEPAY_ALLOWANCE_PENDING      = '_moksafowo_smilepay_invoice_allowance_pending'; // 已送出、結果不明的折讓 {ref, no, amount, untaxed, date, refund_id}.

	public const TAPPAY_ORDER_NUMBER        = '_moksafowo_tappay_order_number';       // 送 pay-by-prime 的 order_number（冪等鍵）.
	public const TAPPAY_SENT_ORDER_NUMBER   = '_moksafowo_tappay_sent_order_number';  // 每次送出的 order_number 各一筆（重付換編號後，舊編號的通知仍找得到訂單）.
	public const TAPPAY_REC_TRADE_ID        = '_moksafowo_tappay_rec_trade_id';        // TapPay 交易主鍵（refund / query 用）.
	public const TAPPAY_BANK_TRANSACTION_ID = '_moksafowo_tappay_bank_transaction_id'; // 收單行交易序號.
	public const TAPPAY_AUTH_CODE           = '_moksafowo_tappay_auth_code';           // 授權碼.
	public const TAPPAY_CARD_LAST4          = '_moksafowo_tappay_card_last4';          // 卡號末四碼.
	public const TAPPAY_CARD_BIN            = '_moksafowo_tappay_card_bin';            // 卡號前六碼（BIN）.
	public const TAPPAY_CARD_ISSUER         = '_moksafowo_tappay_card_issuer';         // 發卡行.
	public const TAPPAY_TRANSACTION_STATUS  = '_moksafowo_tappay_transaction_status';  // pay-by-prime / notify 回傳 status.
	public const TAPPAY_PAYMENT_URL         = '_moksafowo_tappay_payment_url';         // 3DS 驗證跳轉 URL.
	public const TAPPAY_THREE_DOMAIN_SECURE = '_moksafowo_tappay_three_domain_secure'; // 是否走 3DS（yes|no）.
	public const TAPPAY_PAID_AT             = '_moksafowo_tappay_paid_at';             // 入帳時間（毫秒 epoch）.
	public const TAPPAY_CARD_KEY            = '_moksafowo_tappay_card_key';            // 記住的卡片金鑰（訂閱續扣用）.
	public const TAPPAY_CARD_TOKEN          = '_moksafowo_tappay_card_token';          // 記住的卡片代碼（訂閱續扣用）.
	public const TAPPAY_PENDING_CARD_KEY    = '_moksafowo_tappay_pending_card_key';    // 3D 驗證完成前暫存的卡片金鑰.
	public const TAPPAY_PENDING_CARD_TOKEN  = '_moksafowo_tappay_pending_card_token';  // 3D 驗證完成前暫存的卡片代碼.

	public const ECPAY_MTN_HISTORY = '_moksafowo_ecpay_mtn_history'; // 綠界全方位金流送出過的 MerchantTradeNo（通知只套用到送過該編號的訂單）.

	// WPSubscription 訂閱（subscrpt_order 文章的 post meta）：由哪個付款方式續扣.
	public const WPS_GATEWAY = '_moksafowo_wps_gateway';

	// 收到錢但不能自動入帳、保留給店家核對的訂單：取消後才收到，或金額不符（核對前同一張單的付款通知都不再自動入帳）.
	public const PAID_AFTER_CANCEL = '_moksafowo_paid_after_cancel';

	// 這張單收過錢的交易（order＝訂單 ID，trades＝交易編號），退款後同一筆的通知再來就不重複入帳.
	public const PAID_TRADES = '_moksafowo_paid_trades';

	// 測試模式收到付款成功通知而轉保留的訂單（測試環境沒有實際收款，不自動入帳）.
	public const SANDBOX_PAYMENT_HELD = '_moksafowo_sandbox_payment_held';

	// 已寄信通知站長的重複付款交易編號（逗號分隔）.
	public const DUPLICATE_PAYMENT_ALERTED = '_moksafowo_duplicate_payment_alerted';
	public const UNPAID_NOTICE_SEEN        = '_moksafowo_unpaid_notice_seen'; // 已留過備註、沒改訂單的未付款通知.
	public const LATEST_PAYMENT_NO         = '_moksafowo_latest_payment_no'; // 最近一次送去付款的單號；各家的單號欄位會被較早那次的付款成功改掉，這個不會.

	// 已通知站長的金額不符「交易編號:金額」.
	public const AMOUNT_MISMATCH_ALERTED = '_moksafowo_amount_mismatch_alerted';

	// 結束的訂閱等著撤銷存在金流的卡；值是已經延後的次數.
	public const CARD_REVOKE_DELAYS = '_moksafowo_card_revoke_delays';

	/** 可再次扣款的卡片憑證，解除安裝時清掉。新增記卡的金流要加進來。 */
	public const PAYMENT_CREDENTIALS = [
		self::ECPAY_BIND_CARD_ID,
		self::ECPAY_BIND_MEMBER_ID,
		self::LINEPAY_REGKEY,
		self::PAYUNI_CREDIT_TOKEN_ID,
		self::PAYUNI_CREDIT_TOKEN_LIFE,
		self::PCHOMEPAY_CARD_NO_TOKEN,
		self::SLP_CUSTOMER_ID,
		self::SLP_INSTRUMENT_ID,
		self::TAPPAY_CARD_KEY,
		self::TAPPAY_CARD_TOKEN,
		self::TAPPAY_PENDING_CARD_KEY,
		self::TAPPAY_PENDING_CARD_TOKEN,
	];

	private function __construct() {}
}
