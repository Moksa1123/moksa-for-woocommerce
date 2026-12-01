// WC settings 沒提供 wrapper hook，用 JS 把 h2 + p + form-table 三組元素打包成 .moksafowo-section-card
(function(){
	// 收合狀態記在 cookie，伺服器端（Ui::render_card_open）直接輸出成收合的卡片，頁面一出來就是對的。
	// cookie 裡只存卡片的短代號（PHP 由標題算出、放在 data-moksafowo-key），不存整段標題。
	var COOKIE = 'moksafowo_settings_collapsed';
	var STORAGE_KEY = 'moksafowo_settings_collapsed_v1';
	// 瀏覽器儲存空間裡用標題記的收合紀錄：讀到就轉成 cookie 後刪除。
	var stored = null;
	var migrated = [];
	try { stored = JSON.parse(localStorage.getItem(STORAGE_KEY)); } catch(e){ stored = null; }
	function cookiePath(){
		// 網站裝在子目錄時後台是 /<子目錄>/wp-admin/，cookie 路徑要跟著。
		var m = location.pathname.match(/^.*?\/wp-admin\//);
		return m ? m[0] : '/';
	}
	function loadCollapsed(){
		var m = document.cookie.match(new RegExp('(?:^|; )' + COOKIE + '=([^;]*)'));
		var list = null;
		if(m){ try { list = JSON.parse(decodeURIComponent(m[1])); } catch(e){ list = null; } }
		var state = {};
		if(Array.isArray(list)){
			list.forEach(function(k){ if(typeof k === 'string') state[k] = 1; });
		}
		return state;
	}
	function saveCollapsed(state){
		var value = encodeURIComponent(JSON.stringify(Object.keys(state)));
		document.cookie = COOKIE + '=' + value + '; path=' + cookiePath() + '; max-age=31536000; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
	}
	// 卡片外框由 PHP 輸出（Ui::as_cards），這裡只補標題文字外層、收合狀態與鍵盤操作。
	function setup(card, h2, collapsedState){
		if(card.getAttribute('data-moksafowo-bound')) return;
		card.setAttribute('data-moksafowo-bound', '1');
		// 把 h2 內的文字節點包進 span — accent line 跟著文字寬度延伸
		if(!h2.querySelector('.moksafowo-h2-text')){
			var span = document.createElement('span');
			span.className = 'moksafowo-h2-text';
			while(h2.firstChild) span.appendChild(h2.firstChild);
			h2.appendChild(span);
		}
		// 伺服器端輸出的卡片已經帶好代號；JS 包出來的卡片用標題文字。
		var title = h2.querySelector('.moksafowo-h2-text').textContent.trim();
		var key = card.getAttribute('data-moksafowo-key') || title;
		card.setAttribute('data-moksafowo-key', key);
		if(stored && stored[title]){ collapsedState[key] = 1; migrated.push(title); }
		if(collapsedState[key]) card.classList.add('is-collapsed');
		bindToggle(card, h2, key, collapsedState);
	}
	function group(){
		var collapsedState = loadCollapsed();
		var heads = document.querySelectorAll('#mainform h2');
		heads.forEach(function(h2){
			if(h2.classList.contains('screen-reader-text') || h2.closest('.moksafowo-intro') || h2.closest('.moksafowo-subsection-banner')) return;
			var parent = h2.parentElement;
			if(parent && parent.classList.contains('moksafowo-section-card')){
				setup(parent, h2, collapsedState);
				return;
			}
			if(h2.closest('.moksafowo-section-card')) return;
			// 還沒改成 PHP 輸出卡片的頁面：照舊把 h2 + 說明 + form-table 包起來。
			var card = document.createElement('div');
			card.className = 'moksafowo-section-card';
			h2.parentNode.insertBefore(card, h2);
			card.appendChild(h2);
			var next = card.nextElementSibling;
			while(next){
				var isDesc  = (next.tagName === 'P' || next.tagName === 'DIV') && !next.classList.contains('moksafowo-section-card');
				var isTable = next.tagName === 'TABLE' && /\bform-table\b/.test(next.className);
				if(!isDesc && !isTable) break;
				var temp = next.nextElementSibling;
				card.appendChild(next);
				next = temp;
			}
			setup(card, h2, collapsedState);
		});
		if(stored && migrated.length){
			saveCollapsed(collapsedState);
			migrated.forEach(function(t){ delete stored[t]; });
			try {
				if(Object.keys(stored).length) localStorage.setItem(STORAGE_KEY, JSON.stringify(stored));
				else localStorage.removeItem(STORAGE_KEY);
			} catch(e){}
		}
	}
	function bindToggle(card, h2, key, collapsedState){
		// click toggle + a11y
		h2.setAttribute('role','button');
		h2.setAttribute('tabindex','0');
		h2.setAttribute('aria-expanded', collapsedState[key] ? 'false' : 'true');
		function toggle(){
			card.classList.toggle('is-collapsed');
			var nowCollapsed = card.classList.contains('is-collapsed');
			h2.setAttribute('aria-expanded', nowCollapsed ? 'false' : 'true');
			var st = loadCollapsed();
			if(nowCollapsed) st[key] = 1; else delete st[key];
			saveCollapsed(st);
		}
		h2.addEventListener('click', toggle);
		h2.addEventListener('keydown', function(e){
			if(e.key === 'Enter' || e.key === ' '){
				e.preventDefault();
				toggle();
			}
		});
	}
	// 批次列印介面 — 兩個 checkbox 互斥（XOR：勾一個自動取消另一個）
	function bindMutualExclusion(){
		var inputs = document.querySelectorAll('#moksafowo_shipping_bulk_print_mode_basic, #moksafowo_shipping_bulk_print_mode_advanced');
		if(inputs.length < 2) return;
		inputs.forEach(function(input){
			input.addEventListener('change', function(){
				if(!this.checked) return;
				inputs.forEach(function(other){
					if(other !== input) other.checked = false;
				});
			});
		});
	}
	// 區塊總開關關掉時其餘設定變灰：由 settings-polish.css 依開關狀態處理，頁面一出來就是對的。
	function init(){ group(); bindMutualExclusion(); }
	if(document.readyState==='loading') document.addEventListener('DOMContentLoaded', init);
	else init();
})();
