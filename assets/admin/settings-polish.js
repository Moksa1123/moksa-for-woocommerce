// WC 設定頁沒有 wrapper hook，用 JS 把 h2 + p + form-table 包成卡片。
(function(){
	// 收合狀態記在 cookie，讓伺服器直接輸出收合的卡片；只存卡片的短代號。
	var COOKIE = 'moksafowo_settings_collapsed';
	var STORAGE_KEY = 'moksafowo_settings_collapsed_v1';
	// 舊的 localStorage 紀錄：轉成 cookie 後刪除。
	var stored = null;
	var migrated = [];
	try { stored = JSON.parse(localStorage.getItem(STORAGE_KEY)); } catch(e){ stored = null; }
	function cookiePath(){
		// 網站裝在子目錄時 cookie 路徑要跟著。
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
	function setup(card, h2, collapsedState){
		if(card.getAttribute('data-moksafowo-bound')) return;
		card.setAttribute('data-moksafowo-bound', '1');
		// 包進 span，accent line 才會跟著文字寬度。
		if(!h2.querySelector('.moksafowo-h2-text')){
			var span = document.createElement('span');
			span.className = 'moksafowo-h2-text';
			while(h2.firstChild) span.appendChild(h2.firstChild);
			h2.appendChild(span);
		}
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
			// 還沒改成 PHP 輸出卡片的頁面。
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
	// 總開關關掉時的變灰由 settings-polish.css 處理。
	function init(){ group(); bindMutualExclusion(); }
	if(document.readyState==='loading') document.addEventListener('DOMContentLoaded', init);
	else init();
})();
