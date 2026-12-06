# WooCommerce LINE 訂單通知

當 WooCommerce 有新訂單或訂單取消時，透過 LINE Messaging API 發送通知至指定的 LINE 群組。

## ✨ 功能

*   可選擇在新訂單建立時 **或** 訂單狀態變更為「處理中」時發送通知 (兩者擇一)。
*   訂單狀態變更為「已取消」時可選擇是否發送通知。
*   支援自訂通知訊息模板 (新訂單/處理中 及 取消訂單)，可使用訂單相關的簡碼。
*   透過 Webhook 自動偵測可用的 LINE 群組。
*   優先使用 `wp-config.php` 中的常數設定 API 金鑰，提高安全性。

## 📋 需求

*   WordPress
*   WooCommerce 已安裝並啟用。
*   LINE Developer 帳號及一個 Messaging API Channel。

## 🚀 安裝

1.  下載此外掛的 `.zip` 檔。
2.  在 WordPress 後台，前往「外掛」>「安裝外掛」>「上傳外掛」。
3.  選擇下載的 `.zip` 檔並上傳。
4.  啟用此外掛。

## ⚙️ 設定

啟用外掛後，請進行以下設定：

1.  **取得 LINE API 金鑰**:
    *   前往 [LINE Developers Console](https://developers.line.biz/console/)。
    *   建立或選擇一個 Messaging API Channel。
    *   取得您的 **Channel Secret** 和一個 **Channel Access Token** (long-lived)。

2.  **設定 API 金鑰 (二選一)**:
    *   **(建議)** 在 `wp-config.php` 中加入 (放在 `/* That's all... */` 前面)：
        ```php
        define('WOO_LINE_CHANNEL_ACCESS_TOKEN', '你的存取權杖');
        define('WOO_LINE_CHANNEL_SECRET', '你的頻道密鑰');
        ```
    *   或在 WordPress 後台「設定」>「LINE 通知設定」頁面填寫。

3.  **設定 Webhook URL**:
    *   在「LINE 通知設定」頁面複製「Webhook URL」。
    *   貼到 LINE Developers Console 的 Messaging API Channel 設定中的「Webhook URL」欄位。
    *   啟用「Use webhook」。

4.  **讓外掛偵測群組**:
    *   將您的 LINE Bot 加入目標 LINE 群組。
    *   在該群組中**發送任意訊息**。
    *   <span style="color:red;">**重要提醒：**</span> 請務必到 [LINE Official Account Manager](https://manager.line.biz/) > 您的官方帳號 > 「設定」 > 「帳號設定」 > 「功能設定」 > 確認「允許被加入群組或多人聊天室」的選項是 **開啟** 的，否則您將無法將 Bot 加入群組。

5.  **選擇目標群組**:
    *   回到「LINE 通知設定」頁面。
    *   在「LINE 群組 ID」下拉選單中選擇您要接收通知的群組。

6.  **選擇通知時機**:
    *   在「主要通知觸發點」選擇「任何新訂單建立時」**或**「訂單狀態變更為『處理中』時」發送通知。
    *   若需要在訂單取消時也收到通知，請勾選「訂單取消時發送通知」。

7.  **自訂訊息 (可選)**:
    *   修改「新訂單通知模板」和「取消訂單通知模板」。(處理中訂單會共用新訂單模板)

8.  **啟用除錯紀錄 (可選)**:
    *   勾選「啟用除錯紀錄」選項，會將外掛運作時的詳細錯誤訊息記錄到伺服器的錯誤記錄檔中。這在排查問題時很有用，但在正常運作下建議保持關閉。

9.  **儲存設定**: 如果您在設定頁面做了任何修改，請點擊「儲存設定」。

10. **測試**: 點擊「發送簡單測試訊息」或「使用最新訂單測試」按鈕確認設定是否成功。

## 🛠️ 疑難排解

*   **收不到通知**:
    *   檢查 Channel Access Token、Channel Secret 和 Group ID 是否正確設定。
    *   確認 Webhook URL 已正確填入 LINE Developers Console 且已啟用。
    *   確認 Bot 確實是群組成員。
    *   確認測試訊息是否能成功發送。
*   **群組 ID 下拉選單是空的**:
    *   確認 Bot 已加入群組。
    *   確認您已在該群組中發送過訊息。
    *   稍待片刻，然後重新整理設定頁面。

## 📜 更新日誌 (Changelog)

= 1.3.0 = (2026-12-06)
*   **新增**：支援 WooCommerce 區塊結帳（Checkout Block / Store API）新訂單通知，並正式宣告相容於 WooCommerce HPOS（高效能訂單儲存空間）。
*   **新增**：加入原子防重發鎖機制（支援外部物件快取與資料庫 UNIQUE 鍵）與過期鎖自動恢復，避免並發請求造成重複推播。
*   **改進**：LINE 訊息超過 5,000 字元上限時，依 UTF-16 code units 自動安全截斷，避免含 emoji 或多位元組中文字的長訊息被 API 拒收。
*   **改進**：`[order-id]` 改用 `$order->get_order_number()`、`[total]` 依 WooCommerce 價格小數位數格式化、`[order-admin-link]` 依 HPOS 狀態動態組合連結（避免前台／Webhook 權限不足時回傳空值或含 HTML 實體）。
*   **改進**：簡碼替換改為單次 `strtr()` 並正規化換行與多餘空行，避免二次替換或誤刪客戶備註中的中括號文字。
*   **改進**：後台一鍵複製新增非 HTTPS 環境 fallback 與連點計時器防閃爍，並移除後台腳本多餘的 jQuery 相依。
*   **修正**：語系載入移至 `init` 階段以符合 WordPress 6.7+ 規範；後台設定頁補齊權限檢查與已儲存群組回退顯示。
*   **修正**：強化 API JSON 回應解析、Webhook 群組名稱邊界值、以及最新訂單查詢排除退款單等防護，並補齊所有 PHP 函式型別標註。

= 1.2.2 = (2026-07-21)
*   **修正**：Webhook `leave` 事件因邏輯錯誤永遠不會從群組列表移除已離開的群組。
*   **修正**：訂單通知去重改用訂單物件 meta API，相容 WooCommerce HPOS。
*   **修正**：`[order-admin-link]` 改用 `$order->get_edit_order_url()`，同時支援 HPOS 與傳統訂單儲存。
*   **修正**：外掛啟用時改以 `is_plugin_active` 檢查 WooCommerce，避免因 class 尚未載入而誤判失敗。
*   **修正**：`get_option('woo_line_settings')` 補上預設空陣列，避免 PHP 8 在尚未儲存設定時出現警告。
*   **修正**：後台提示訊息與簡碼區塊 ID 輸出改為正確跳脫，避免 XSS。
*   **修正**：API 預設訊息模板與設定頁預設值不一致的問題；`processing` 通知與 `new_order` 共用去重鍵。

= 1.2.1 = (2025-04-01)
*   **新增**：新增 `[order-admin-link]` 簡碼，可在通知模板中顯示訂單的後台管理連結。

= 1.2.0 = (2025-03-30)
*   **新增**：允許使用者選擇在「訂單狀態變為處理中時」才觸發主要通知，取代原先僅能在新訂單建立時觸發的選項 (兩者擇一)。
*   **修正**：解決了在設定頁面清空模板編輯區後，無法正確載入預設模板的問題。

= 1.1.7 = (2025-03-30)
*   **新增**: 新增 `[shipping-method]` 簡碼，可在通知模板中顯示訂單的運送方式名稱。

= 1.1.6 = (2025-03-30)
*   **改進**: JavaScript 分離。

= 1.1.5 = (2025-03-30)
*   **修正**: 解決在剛儲存設定或沒有新訂單產生時，「使用最新訂單測試」按鈕可能因設定載入不及時而無法成功發送通知的問題。現在測試功能會即時讀取最新設定。

= 1.1.4 = (2025-03-30)
*   **新增**: 在設定頁面加入「維護工具」，提供「清除已儲存群組列表」功能，方便用戶在需要時重置外掛自動儲存的群組紀錄。 