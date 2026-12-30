/**
 * YS MCP 後台（MCP 系統設定、連線 AI 助理共用）：AJAX 表單、動作按鈕、彈窗（建立／編輯連線、金鑰視窗）、
 * 權限元件（全選、全部、全部取消、預設組合）、依用戶端分頁的教學、複製按鈕、核准單展開時讀內容、權限範圍選擇器、
 * 使用者搜尋、專用帳號精靈
 *
 * 寫入一律 POST 到 admin-ajax（action＋nonce），伺服器端再驗 nonce 與權限（系統設定：manage_options；個人頁：ys_mcp_connect＋只能動自己的）。
 * 金鑰只在建立、重新產生那次的 AJAX 回應裡，只放進彈窗；不寫進 localStorage、網址或 console，關掉彈窗（或離開頁面）就從 DOM 清掉。
 * 伺服器回的文字一律用 textContent 放進畫面；只有核准單內容（伺服器端已全部跳脫的 html）用 innerHTML。
 */
( function () {
	'use strict';

	var cfg = window.ysMcpAdmin || {};
	var i18n = cfg.i18n || {};

	function setStatus( host, text, isError ) {
		var el = host && host.querySelector( '[data-ys-mcp-status]' );
		if ( ! el ) {
			return;
		}
		el.textContent = text || '';
		el.classList.toggle( 'is-error', !! isError );
	}

	function post( action, body ) {
		body.append( 'action', action );
		body.append( 'nonce', cfg.nonce || '' );
		return fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			cache: 'no-store',
			body: body
		} ).then( function ( res ) {
			return res.json().catch( function () {
				return { success: false, data: { message: i18n.failed } };
			} );
		} );
	}

	/* ───── 彈窗（中央 .ysca-modal-backdrop＋.ysca-modal）───── */

	var FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])';
	var openModal = null;
	var openers = new Map();
	// 金鑰欄與帶金鑰的設定範例：頁面原本的內容（「—」與預留字），關窗時換回。
	var originals = new Map();

	document.querySelectorAll( '[data-ys-mcp-secret], [data-ys-mcp-snippet]' ).forEach( function ( node ) {
		originals.set( node, node.textContent );
	} );

	function isShown( node ) {
		return !! ( node.offsetWidth || node.offsetHeight || node.getClientRects().length );
	}

	function focusables( modal ) {
		return Array.prototype.filter.call( modal.querySelectorAll( FOCUSABLE ), isShown );
	}

	function focusInto( modal, target ) {
		var node = target || focusables( modal )[ 0 ];
		if ( ! node ) {
			return;
		}
		if ( ! node.matches( FOCUSABLE ) ) {
			node.setAttribute( 'tabindex', '-1' );
		}
		node.focus( { preventScroll: true } );
	}

	// 清掉彈窗裡的金鑰：金鑰欄換回「—」、設定範例換回預留字、訊息清空、金鑰段與 OAuth 段藏起來。
	function clearSecrets( modal ) {
		modal.querySelectorAll( '[data-ys-mcp-secret], [data-ys-mcp-snippet]' ).forEach( function ( node ) {
			node.textContent = originals.has( node ) ? originals.get( node ) : '';
		} );
		modal.querySelectorAll( '[data-ys-mcp-keyblock], [data-ys-mcp-oauthblock]' ).forEach( function ( node ) {
			node.hidden = true;
		} );
		modal.querySelectorAll( '[data-ys-mcp-info-message], [data-ys-mcp-info-name]' ).forEach( function ( node ) {
			node.textContent = '';
		} );
		modal.removeAttribute( 'data-ys-mcp-key-shown' );
		modal.removeAttribute( 'data-ys-mcp-key-copied' );
	}

	function showModal( modal, opener ) {
		if ( openModal && openModal !== modal ) {
			hideModal( openModal, true );
		}
		openers.set( modal, opener || ( document.activeElement instanceof HTMLElement ? document.activeElement : null ) );
		modal.hidden = false;
		openModal = modal;
	}

	// 關窗：金鑰還沒複製時先確認；清掉金鑰；有變更（建立、產生金鑰）就重新整理頁面，否則焦點回到打開它的按鈕。
	function hideModal( modal, force ) {
		if ( ! force && modal.hasAttribute( 'data-ys-mcp-key-shown' ) && ! modal.hasAttribute( 'data-ys-mcp-key-copied' ) && ! window.confirm( i18n.keyClose || '金鑰還沒複製。關掉這個視窗後就看不到了，只能重新產生。確定關閉？' ) ) {
			return false;
		}
		clearSecrets( modal );
		modal.hidden = true;
		if ( openModal === modal ) {
			openModal = null;
		}
		var opener = openers.get( modal );
		openers.delete( modal );
		if ( modal.hasAttribute( 'data-ys-mcp-reload-on-close' ) ) {
			modal.removeAttribute( 'data-ys-mcp-reload-on-close' );
			window.location.reload();
			return true;
		}
		if ( opener && document.body.contains( opener ) && 'function' === typeof opener.focus ) {
			opener.focus();
		}
		return true;
	}

	// 右上 ×、「取消」、「完成」、「我已保存，關閉」。點背景不關（精靈裡有還沒送出的資料、或只顯示一次的金鑰）。
	document.addEventListener( 'click', function ( event ) {
		var close = event.target.closest( '[data-ys-mcp-modal-close]' );
		var modal = close && close.closest( '[data-ys-mcp-modal]' );
		if ( modal ) {
			hideModal( modal );
		}
	} );

	// 1.4.0：核准規則頁某角色選「不用核准」時，那個角色下面顯示「多個角色取最寬」的提醒；改回其他規則就收起來。
	document.addEventListener( 'change', function ( event ) {
		var select = event.target && event.target.closest ? event.target.closest( '[data-ys-mcp-rule-select]' ) : null;
		var row    = select && select.closest( '.ysca-field' );
		var hint   = row && row.querySelector( '[data-ys-mcp-rule-none-hint]' );
		if ( hint ) {
			hint.hidden = 'none' !== select.value;
		}
	} );

	// Esc 關閉；Tab／Shift＋Tab 鎖在彈窗內。
	document.addEventListener( 'keydown', function ( event ) {
		if ( ! openModal ) {
			return;
		}
		if ( 'Escape' === event.key ) {
			event.preventDefault();
			// 在有字的搜尋框按 Esc 只清掉搜尋字，不關視窗（1.7.2）。
			var typed = event.target;
			if ( typed && typed.matches && typed.matches( 'input[type="search"]' ) && '' !== typed.value ) {
				typed.value = '';
				typed.dispatchEvent( new Event( 'input', { bubbles: true } ) );
				return;
			}
			hideModal( openModal );
			return;
		}
		if ( 'Tab' !== event.key ) {
			return;
		}
		var list = focusables( openModal );
		if ( ! list.length ) {
			event.preventDefault();
			return;
		}
		var first = list[ 0 ];
		var last = list[ list.length - 1 ];
		if ( ! openModal.contains( document.activeElement ) ) {
			event.preventDefault();
			( event.shiftKey ? last : first ).focus();
		} else if ( event.shiftKey && document.activeElement === first ) {
			event.preventDefault();
			last.focus();
		} else if ( ! event.shiftKey && document.activeElement === last ) {
			event.preventDefault();
			first.focus();
		}
	} );

	// 離開頁面（含進入往返快取）前清掉金鑰，返回這一頁時不會還在 DOM 裡。
	window.addEventListener( 'pagehide', function () {
		document.querySelectorAll( '[data-ys-mcp-modal]' ).forEach( clearSecrets );
	} );

	/* ───── 依 AI 用戶端分頁的教學（partials/client-guide.php）───── */

	// 用戶端 → 教學分頁（Claude Code 在 Claude 頁的金鑰段；Codex 有自己的分頁，1.0.0）。
	var CLIENT_PANEL = { chatgpt: 'chatgpt', claude: 'claude', 'claude-code': 'claude', codex: 'codex', cursor: 'cursor', other: 'other' };

	function selectTab( guide, slug, focus ) {
		guide.querySelectorAll( '[data-ys-mcp-guide-tab]' ).forEach( function ( tab ) {
			var on = slug === tab.getAttribute( 'data-ys-mcp-guide-tab' );
			tab.classList.toggle( 'is-active', on );
			tab.setAttribute( 'aria-selected', on ? 'true' : 'false' );
			tab.setAttribute( 'tabindex', on ? '0' : '-1' );
			if ( on && focus ) {
				tab.focus();
			}
		} );
		guide.querySelectorAll( '[data-ys-mcp-guide-panel]' ).forEach( function ( panel ) {
			panel.hidden = slug !== panel.getAttribute( 'data-ys-mcp-guide-panel' );
		} );
	}

	// 分頁的鍵盤操作：左右鍵換頁、Home／End 到頭尾（WAI-ARIA tabs）。
	function tabKeys( bar, choose ) {
		bar.addEventListener( 'keydown', function ( event ) {
			if ( -1 === [ 'ArrowLeft', 'ArrowRight', 'Home', 'End' ].indexOf( event.key ) ) {
				return;
			}
			var tabs = Array.prototype.filter.call( bar.querySelectorAll( '[role="tab"]' ), function ( tab ) {
				return ! tab.hidden;
			} );
			var at = tabs.indexOf( document.activeElement );
			if ( -1 === at ) {
				return;
			}
			event.preventDefault();
			var to = at;
			if ( 'Home' === event.key ) {
				to = 0;
			} else if ( 'End' === event.key ) {
				to = tabs.length - 1;
			} else {
				to = ( at + ( 'ArrowRight' === event.key ? 1 : -1 ) + tabs.length ) % tabs.length;
			}
			choose( tabs[ to ] );
		} );
	}

	document.querySelectorAll( '[data-ys-mcp-guide]' ).forEach( function ( guide ) {
		var bar = guide.querySelector( '[data-ys-mcp-guide-tabs]' );
		if ( ! bar ) {
			return;
		}
		bar.addEventListener( 'click', function ( event ) {
			var tab = event.target.closest( '[data-ys-mcp-guide-tab]' );
			if ( tab ) {
				selectTab( guide, tab.getAttribute( 'data-ys-mcp-guide-tab' ), false );
			}
		} );
		tabKeys( bar, function ( tab ) {
			selectTab( guide, tab.getAttribute( 'data-ys-mcp-guide-tab' ), true );
		} );
	} );

	// 彈窗裡的教學只露需要的部分：panels＝要留的分頁（只剩一頁就藏分頁列）、auth＝只留 oauth 或 key 段；
	// 「開始前先建立連線」一律藏（已經建好了）。
	function narrowGuide( root, panels, auth ) {
		root.querySelectorAll( '[data-ys-mcp-guide]' ).forEach( function ( guide ) {
			guide.querySelectorAll( '[data-ys-mcp-guide-tab]' ).forEach( function ( tab ) {
				tab.hidden = -1 === panels.indexOf( tab.getAttribute( 'data-ys-mcp-guide-tab' ) );
			} );
			var bar = guide.querySelector( '[data-ys-mcp-guide-tabs]' );
			if ( bar ) {
				bar.hidden = panels.length < 2;
			}
			guide.querySelectorAll( '[data-ys-mcp-guide-auth]' ).forEach( function ( block ) {
				block.hidden = '' !== auth && auth !== block.getAttribute( 'data-ys-mcp-guide-auth' );
			} );
			guide.querySelectorAll( '[data-ys-mcp-guide-prep]' ).forEach( function ( prep ) {
				prep.hidden = true;
			} );
			selectTab( guide, panels[ 0 ], false );
		} );
	}

	/* ───── 連線資訊（建立完成、金鑰視窗）───── */

	// 訊息、金鑰、帶金鑰的設定範例只從這次的 AJAX 回應填進彈窗。
	function fillInfo( modal, data ) {
		var message = modal.querySelector( '[data-ys-mcp-info-message]' );
		if ( message ) {
			message.textContent = data.message || '';
		}
		var keyblock = modal.querySelector( '[data-ys-mcp-keyblock]' );
		if ( data.key && keyblock ) {
			keyblock.querySelector( '[data-ys-mcp-secret]' ).textContent = data.key;
			var snippets = data.snippets && 'object' === typeof data.snippets ? data.snippets : {};
			modal.querySelectorAll( '[data-ys-mcp-snippet]' ).forEach( function ( node ) {
				var name = node.getAttribute( 'data-ys-mcp-snippet' );
				if ( 'string' === typeof snippets[ name ] ) {
					node.textContent = snippets[ name ];
				}
			} );
			keyblock.hidden = false;
			modal.setAttribute( 'data-ys-mcp-key-shown', '1' );
			modal.removeAttribute( 'data-ys-mcp-key-copied' );
		}
		var oauthblock = modal.querySelector( '[data-ys-mcp-oauthblock]' );
		if ( oauthblock ) {
			oauthblock.hidden = ! ( 'oauth' === data.auth && ! data.key );
			var name = oauthblock.querySelector( '[data-ys-mcp-info-name]' );
			if ( name ) {
				name.textContent = data.name || '';
			}
		}
	}

	// 金鑰視窗（重新產生、產生金鑰；系統設定的建立代理、快速建立、專用帳號精靈）。這幾個入口沒有指定用戶端：分頁留所有能用金鑰連線的，說明只留金鑰段。
	function showKeyModal( data, opener, opts ) {
		var modal = document.querySelector( '[data-ys-mcp-modal="key"]' );
		if ( ! modal || ! data || ! data.key ) {
			return false;
		}
		opts = opts || {};
		clearSecrets( modal );
		fillInfo( modal, data );
		narrowGuide( modal, [ 'claude', 'codex', 'cursor', 'other' ], 'key' );
		var next = modal.querySelector( '[data-ys-mcp-info-next]' );
		if ( next ) {
			next.hidden = ! ( opts.next && data.next );
			if ( ! next.hidden ) {
				next.setAttribute( 'href', data.next );
			}
		}
		if ( opts.reload ) {
			modal.setAttribute( 'data-ys-mcp-reload-on-close', '1' );
		}
		showModal( modal, opener );
		focusInto( modal, modal.querySelector( '[data-ys-mcp-modal-title]' ) );
		return true;
	}

	/* ───── 權限元件（partials/grants-table.php）───── */

	// 全選、「全部」、預設組合只勾 data-ys-mcp-bulk 的列（可以勾、在權限上限內、帳號也有權限）；
	// 剛勾起來、模式沒被手動改過的列設成預設模式（data-ys-mcp-default）。送出時只送有勾的列。
	var pickers = new Map();

	// 表單裡的搜尋框按 Enter 只是找，不要把整張表單送出去。
	function noSubmit( event ) {
		if ( 'Enter' === event.key ) {
			event.preventDefault();
		}
	}

	function makePicker( picker ) {
		var summary = picker.querySelector( '[data-ys-mcp-grant-summary]' );

		function rows( root ) {
			return ( root || picker ).querySelectorAll( 'tr[data-ys-mcp-grant-row]' );
		}
		function box( row ) {
			return row.querySelector( 'input[data-ys-mcp-grant]' );
		}
		function select( row ) {
			return row.querySelector( 'select[data-ys-mcp-mode]' );
		}
		function lockedMode( row ) {
			return row.querySelector( 'input[type="hidden"][name^="modes["]' );
		}
		function usable( row ) {
			var b = box( row );
			return !! b && ! b.disabled;
		}
		function bulk( row ) {
			return usable( row ) && row.hasAttribute( 'data-ys-mcp-bulk' );
		}
		function modeOf( row ) {
			var s = select( row );
			if ( s ) {
				return s.value;
			}
			var locked = lockedMode( row );
			return locked ? locked.value : ( row.getAttribute( 'data-ys-mcp-default' ) || 'auto' );
		}
		function defaultMode( row ) {
			var s = select( row );
			if ( s && ! s.hasAttribute( 'data-ys-mcp-touched' ) ) {
				s.value = row.getAttribute( 'data-ys-mcp-default' ) || 'auto';
			}
		}
		function check( row, on ) {
			var b = box( row );
			if ( ! usable( row ) || b.checked === on ) {
				return;
			}
			b.checked = on;
			if ( on ) {
				defaultMode( row );
			}
		}
		function refresh( prefix ) {
			picker.querySelectorAll( '[data-ys-mcp-grant-group]' ).forEach( function ( group ) {
				var all = group.querySelector( '[data-ys-mcp-group-all]' );
				var total = 0;
				var on = 0;
				var picked = 0;
				rows( group ).forEach( function ( row ) {
					var b = box( row );
					if ( b && b.checked ) {
						picked++;
					}
					if ( bulk( row ) ) {
						total++;
						if ( b.checked ) {
							on++;
						}
					}
				} );
				if ( all ) {
					all.checked = total > 0 && on === total;
					all.indeterminate = on > 0 && on < total;
				}
				var count = group.querySelector( '[data-ys-mcp-group-count]' );
				if ( count ) {
					count.textContent = String( picked );
				}
			} );
			var picked = 0;
			var approval = 0;
			rows().forEach( function ( row ) {
				if ( usable( row ) && box( row ).checked ) {
					picked++;
					if ( 'approval' === modeOf( row ) ) {
						approval++;
					}
				}
			} );
			if ( summary ) {
				summary.textContent = ( prefix || '' ) + '已選 ' + picked + ' 支工具，其中 ' + approval + ' 支要核准。';
			}
		}

		picker.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '[data-ys-mcp-grant-preset], [data-ys-mcp-grant-all], [data-ys-mcp-grant-none]' );
			if ( ! button ) {
				return;
			}
			var prefix = '';
			if ( button.hasAttribute( 'data-ys-mcp-grant-none' ) ) {
				rows().forEach( function ( row ) {
					check( row, false );
				} );
				prefix = '已全部取消。';
			} else if ( button.hasAttribute( 'data-ys-mcp-grant-all' ) ) {
				rows().forEach( function ( row ) {
					if ( bulk( row ) ) {
						check( row, true );
					}
				} );
				prefix = '已勾選全部可以用的工具：';
			} else {
				var slug = ' ' + button.getAttribute( 'data-ys-mcp-grant-preset' ) + ' ';
				var skipped = 0;
				rows().forEach( function ( row ) {
					if ( -1 === ( ' ' + ( row.getAttribute( 'data-ys-mcp-presets' ) || '' ) + ' ' ).indexOf( slug ) ) {
						return;
					}
					if ( bulk( row ) ) {
						check( row, true );
					} else {
						skipped++;
					}
				} );
				// 組合裡超出上限或帳號沒權限的工具不會加入，要講出來（每列的原因寫在列上）。
				prefix = '已加入「' + button.textContent.replace( /^＋/, '' ) + '」' + ( skipped ? '（' + skipped + ' 支不能勾，沒加入）' : '' ) + '：';
			}
			refresh( prefix );
		} );

		picker.addEventListener( 'change', function ( event ) {
			var target = event.target;
			if ( target.matches( '[data-ys-mcp-group-all]' ) ) {
				var on = target.checked;
				rows( target.closest( '[data-ys-mcp-grant-group]' ) ).forEach( function ( row ) {
					if ( bulk( row ) ) {
						check( row, on );
					}
				} );
			} else if ( target.matches( 'input[data-ys-mcp-grant]' ) ) {
				if ( target.checked ) {
					defaultMode( target.closest( 'tr' ) );
				}
			} else if ( target.matches( 'select[data-ys-mcp-mode]' ) ) {
				target.setAttribute( 'data-ys-mcp-touched', '1' );
			} else {
				return;
			}
			refresh( '' );
		} );

		// 搜尋（1.7.2）：比對顯示名稱與工具名稱，只留符合的列，有符合的分類打開；清掉搜尋就回到原本的開合。
		// 搜尋時不出分類的「全選」與上面的「全部」「全部取消」：它們會連看不到的工具一起動。搜尋框沒有欄位名稱，不會送出。
		var search = picker.querySelector( '[data-ys-mcp-grant-search]' );
		var opened = null;
		function find() {
			var q = search ? search.value.trim().toLowerCase() : '';
			var hits = 0;
			picker.querySelectorAll( '[data-ys-mcp-grant-group]' ).forEach( function ( group, at ) {
				var fold = group.querySelector( 'details' );
				var here = 0;
				rows( group ).forEach( function ( row ) {
					var match = '' === q || -1 !== toolText( row ).indexOf( q );
					row.hidden = ! match;
					here += match ? 1 : 0;
				} );
				hits += here;
				group.hidden = 0 === here;
				group.querySelector( '[data-ys-mcp-group-all]' ).hidden = '' !== q;
				if ( '' !== q ) {
					fold.open = here > 0;
				} else if ( opened ) {
					fold.open = opened[ at ];
				}
			} );
			picker.querySelector( '[data-ys-mcp-grant-nomatch]' ).hidden = hits > 0;
			picker.querySelectorAll( '[data-ys-mcp-grant-all], [data-ys-mcp-grant-none]' ).forEach( function ( button ) {
				button.hidden = '' !== q;
			} );
		}
		function toolText( row ) {
			var names = row.querySelectorAll( 'label, .ys-mcp-toolname' );
			return ( row.getAttribute( 'data-ys-mcp-ability' ) + ' ' + Array.prototype.map.call( names, function ( node ) {
				return node.textContent;
			} ).join( ' ' ) ).toLowerCase();
		}
		if ( search ) {
			search.addEventListener( 'input', function () {
				if ( ! opened ) {
					opened = Array.prototype.map.call( picker.querySelectorAll( '[data-ys-mcp-grant-group] > details' ), function ( fold ) {
						return fold.open;
					} );
				}
				find();
				if ( '' === search.value.trim() ) {
					opened = null;
				}
			} );
			search.addEventListener( 'keydown', noSubmit );
		}

		var api = {
			refresh: refresh,
			// 全部不勾、模式回到預設、分類收起來（建立連線）。
			reset: function () {
				if ( search ) {
					search.value = '';
					opened = null;
					find();
				}
				rows().forEach( function ( row ) {
					var b = box( row );
					if ( b ) {
						b.checked = false;
					}
					var s = select( row );
					if ( s ) {
						s.value = row.getAttribute( 'data-ys-mcp-default' ) || 'auto';
						s.removeAttribute( 'data-ys-mcp-touched' );
					}
				} );
				picker.querySelectorAll( 'details' ).forEach( function ( details ) {
					details.open = false;
				} );
				refresh( '' );
			},
			// 套上某個連線的授權（ability → auto／approval；編輯連線）。不能勾的列照樣顯示成已勾（伺服器端保留）。
			// 存下來的模式跟預設不同＝當時手動選的，標成改過，之後的全選不會蓋掉。
			apply: function ( grants ) {
				api.reset();
				rows().forEach( function ( row ) {
					var name = row.getAttribute( 'data-ys-mcp-ability' );
					if ( ! Object.prototype.hasOwnProperty.call( grants, name ) ) {
						return;
					}
					var b = box( row );
					if ( b ) {
						b.checked = true;
					}
					var s = select( row );
					var mode = String( grants[ name ] );
					if ( s && ( 'auto' === mode || 'approval' === mode ) ) {
						s.value = mode;
						if ( mode !== row.getAttribute( 'data-ys-mcp-default' ) ) {
							s.setAttribute( 'data-ys-mcp-touched', '1' );
						}
					}
				} );
				refresh( '' );
			},
			// 只送有勾、可以勾的列（grants[ability]=1、modes[ability]），工具上百個也不會碰到 max_input_vars。
			serialize: function ( body ) {
				rows().forEach( function ( row ) {
					var b = box( row );
					if ( ! b || b.disabled || ! b.checked || ! b.name ) {
						return;
					}
					body.append( b.name, '1' );
					var s = select( row );
					var locked = lockedMode( row );
					if ( s ) {
						body.append( s.name, s.value );
					} else if ( locked ) {
						body.append( locked.name, locked.value );
					}
				} );
			}
		};
		return api;
	}

	document.querySelectorAll( '[data-ys-mcp-grant-picker]' ).forEach( function ( picker ) {
		var api = makePicker( picker );
		pickers.set( picker, api );
		api.refresh( '' );
	} );

	// 表單內容。含權限元件的表單：權限只送有勾的列。
	// data-ys-mcp-skip-empty 的表單不送空值（REST 路由授權有上千個下拉，只送有授權的，避免 max_input_vars）。
	function formBody( form ) {
		var data = new FormData( form );
		var picker = form.querySelector( '[data-ys-mcp-grant-picker]' );
		var out;
		if ( picker && pickers.has( picker ) ) {
			out = new FormData();
			data.forEach( function ( value, key ) {
				if ( 0 !== key.indexOf( 'grants[' ) && 0 !== key.indexOf( 'modes[' ) ) {
					out.append( key, value );
				}
			} );
			pickers.get( picker ).serialize( out );
			return out;
		}
		if ( ! form.hasAttribute( 'data-ys-mcp-skip-empty' ) ) {
			return data;
		}
		out = new FormData();
		data.forEach( function ( value, key ) {
			if ( '' !== value ) {
				out.append( key, value );
			}
		} );
		return out;
	}

	// REST 路由授權的搜尋：只顯示符合的列；有符合的組自動展開。
	document.querySelectorAll( '[data-ys-mcp-route-search]' ).forEach( function ( input ) {
		var form = input.closest( 'form' );
		input.addEventListener( 'keydown', noSubmit );
		input.addEventListener( 'input', function () {
			var q = input.value.trim().toLowerCase();
			form.querySelectorAll( '[data-ys-mcp-route-group]' ).forEach( function ( group ) {
				var hits = 0;
				group.querySelectorAll( 'tr[data-ys-mcp-route]' ).forEach( function ( row ) {
					var match = '' === q || -1 !== row.getAttribute( 'data-ys-mcp-route' ).indexOf( q );
					row.hidden = ! match;
					if ( match ) {
						hits++;
					}
				} );
				group.hidden = 0 === hits;
				if ( '' !== q && hits > 0 ) {
					group.open = true;
				}
			} );
		} );
	} );

	/* ───── 權限範圍選擇器：勾了預設組合，組合包含的工具自動勾起、不能取消 ───── */

	function refreshScope( scope ) {
		var picked = [];
		scope.querySelectorAll( 'input[data-ys-mcp-preset]' ).forEach( function ( box ) {
			if ( box.checked ) {
				picked.push( box.value );
			}
		} );
		var count = 0;
		scope.querySelectorAll( '[data-ys-mcp-tool-row]' ).forEach( function ( row ) {
			var box = row.querySelector( 'input[data-ys-mcp-tool]' );
			var covers = ( row.getAttribute( 'data-ys-mcp-presets' ) || '' ).split( ' ' );
			var covered = picked.some( function ( slug ) {
				return -1 !== covers.indexOf( slug );
			} );
			if ( covered ) {
				if ( ! box.disabled ) {
					box.setAttribute( 'data-ys-mcp-manual', box.checked ? '1' : '0' );
				}
				box.checked = true;
				box.disabled = true;
			} else if ( box.disabled ) {
				box.disabled = false;
				box.checked = '1' === box.getAttribute( 'data-ys-mcp-manual' );
			}
			if ( box.checked ) {
				count++;
			}
		} );
		var counter = scope.querySelector( '[data-ys-mcp-tool-count]' );
		if ( counter ) {
			counter.textContent = String( count );
		}
	}

	document.querySelectorAll( '[data-ys-mcp-scope]' ).forEach( function ( scope ) {
		scope.addEventListener( 'change', function ( event ) {
			if ( event.target.matches( 'input[data-ys-mcp-preset], input[data-ys-mcp-tool]' ) ) {
				refreshScope( scope );
			}
		} );
		var search = scope.querySelector( '[data-ys-mcp-tool-search]' );
		if ( search ) {
			search.addEventListener( 'input', function () {
				var q = search.value.trim().toLowerCase();
				scope.querySelectorAll( '[data-ys-mcp-tool-group]' ).forEach( function ( group ) {
					var hits = 0;
					group.querySelectorAll( '[data-ys-mcp-tool-row]' ).forEach( function ( row ) {
						var match = '' === q || -1 !== ( row.getAttribute( 'data-ys-mcp-tool' ) || '' ).indexOf( q );
						row.hidden = ! match;
						if ( match ) {
							hits++;
						}
					} );
					group.hidden = 0 === hits;
					group.open = '' !== q && hits > 0;
				} );
			} );
		}
		var form = scope.closest( 'form' );
		if ( form ) {
			form.addEventListener( 'reset', function () {
				window.setTimeout( function () {
					scope.querySelectorAll( 'input[data-ys-mcp-tool]' ).forEach( function ( box ) {
						box.disabled = false;
						box.removeAttribute( 'data-ys-mcp-manual' );
					} );
					refreshScope( scope );
				}, 0 );
			} );
		}
		refreshScope( scope );
	} );

	/* ───── 使用者搜尋（存取政策的「指定使用者」）───── */

	document.querySelectorAll( '[data-ys-mcp-userpick]' ).forEach( function ( picker ) {
		var input = picker.querySelector( '[data-ys-mcp-userpick-q]' );
		var list = picker.querySelector( '[data-ys-mcp-userpick-results]' );
		var chips = picker.querySelector( '[data-ys-mcp-userpick-chips]' );
		var empty = picker.querySelector( '[data-ys-mcp-userpick-empty]' );
		var timer = 0;
		var seq = 0;
		if ( ! input || ! list || ! chips ) {
			return;
		}

		function addUser( id, label ) {
			var exists = chips.querySelector( 'input[value="' + String( parseInt( id, 10 ) ) + '"]' );
			if ( exists ) {
				exists.checked = true;
				return;
			}
			var chip = document.createElement( 'label' );
			chip.className = 'ys-admin-chip';
			var box = document.createElement( 'input' );
			box.type = 'checkbox';
			box.name = picker.getAttribute( 'data-ys-mcp-userpick-name' ) || 'users[]';
			box.value = String( parseInt( id, 10 ) );
			box.checked = true;
			var text = document.createElement( 'span' );
			text.textContent = label;
			chip.appendChild( box );
			chip.appendChild( text );
			chips.appendChild( chip );
			if ( empty ) {
				empty.hidden = true;
			}
		}

		function render( users ) {
			list.textContent = '';
			if ( ! users.length ) {
				var none = document.createElement( 'li' );
				none.className = 'ysca-field__hint';
				none.textContent = i18n.noResult || '找不到符合的使用者。';
				list.appendChild( none );
			}
			users.forEach( function ( user ) {
				var li = document.createElement( 'li' );
				var button = document.createElement( 'button' );
				button.type = 'button';
				button.className = 'ys-mcp-picker__item';
				button.setAttribute( 'role', 'option' );
				button.textContent = user.label;
				button.addEventListener( 'click', function () {
					addUser( user.id, user.label );
					list.hidden = true;
					input.value = '';
					input.focus();
				} );
				li.appendChild( button );
				list.appendChild( li );
			} );
			list.hidden = false;
		}

		input.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
			}
			if ( 'Escape' === event.key ) {
				list.hidden = true;
			}
		} );
		input.addEventListener( 'input', function () {
			window.clearTimeout( timer );
			var q = input.value.trim();
			if ( '' === q ) {
				list.hidden = true;
				return;
			}
			timer = window.setTimeout( function () {
				var mine = ++seq;
				var body = new FormData();
				body.append( 'q', q );
				post( 'ys_mcp_user_search', body ).then( function ( res ) {
					if ( mine !== seq ) {
						return;
					}
					render( res && res.success && res.data && Array.isArray( res.data.users ) ? res.data.users : [] );
				} );
			}, 250 );
		} );
	} );

	/* ───── 自訂欄位（1.6.0）：沒開放的列停用名稱與型別；開放後依型別顯示存法、格式或選項 ───── */

	document.querySelectorAll( '[data-ys-mcp-field-row]' ).forEach( function ( row ) {
		var access = row.querySelector( '[data-ys-mcp-field-access]' );
		var type = row.querySelector( '[data-ys-mcp-field-type]' );
		var sync = function () {
			row.querySelectorAll( '[data-ys-mcp-field-set]' ).forEach( function ( input ) {
				input.disabled = 'off' === access.value;
			} );
			row.querySelectorAll( '[data-ys-mcp-field-for]' ).forEach( function ( input ) {
				input.hidden = 'off' === access.value || ! type || input.getAttribute( 'data-ys-mcp-field-for' ) !== type.value;
			} );
		};
		row.addEventListener( 'change', sync );
		sync(); // 瀏覽器回上一頁時會自己填回選單，畫面要跟著。
	} );

	/* ───── 還沒儲存的提醒（1.7.2）─────
	 * 內容跟剛打開（或上次存好）時不同，就在儲存按鈕旁寫「還沒儲存」；改回原樣就拿掉。沒存就離開這一頁，瀏覽器會先問。
	 * 彈窗裡的表單和建立代理的表單（data-ys-mcp-keyform）不算：那是要新建一個，不是改了沒存。
	 */
	var savedForms = new Map();

	function snapshot( form ) {
		var list = [];
		formBody( form ).forEach( function ( value, key ) {
			list.push( key + '=' + ( 'string' === typeof value ? value : value.name ) );
		} );
		return list.join( '\n' );
	}

	// 瀏覽器回上一頁時會把沒存的內容填回來：跟伺服器給的值不同，從頭就算沒存。
	function isRefilled( form ) {
		return Array.prototype.some.call( form.elements, function ( field ) {
			if ( ! field.name || field.disabled ) {
				return false;
			}
			if ( 'checkbox' === field.type || 'radio' === field.type ) {
				return field.checked !== field.defaultChecked;
			}
			if ( 'SELECT' === field.tagName ) {
				var first = Array.prototype.findIndex.call( field.options, function ( option ) {
					return option.defaultSelected;
				} );
				return ! field.multiple && field.selectedIndex !== Math.max( 0, first );
			}
			return ( 'text' === field.type || 'TEXTAREA' === field.tagName ) && field.value !== field.defaultValue;
		} );
	}

	function isUnsaved( form ) {
		return savedForms.has( form ) && snapshot( form ) !== savedForms.get( form );
	}

	function anyUnsaved() {
		return Array.from( savedForms.keys() ).some( isUnsaved );
	}

	function markUnsaved( form ) {
		var on = isUnsaved( form );
		if ( on !== form.hasAttribute( 'data-ys-mcp-dirty' ) ) {
			form.toggleAttribute( 'data-ys-mcp-dirty', on );
			setStatus( form, on ? i18n.unsaved : '' );
		}
	}

	document.querySelectorAll( 'form[data-ys-mcp-form]' ).forEach( function ( form ) {
		if ( form.matches( '[data-ys-mcp-keyform], [data-ys-mcp-modal] *' ) ) {
			return;
		}
		savedForms.set( form, isRefilled( form ) ? null : snapshot( form ) );
		[ 'input', 'change', 'click' ].forEach( function ( name ) {
			form.addEventListener( name, function () {
				markUnsaved( form );
			} );
		} );
		markUnsaved( form );
	} );

	window.addEventListener( 'beforeunload', function ( event ) {
		if ( anyUnsaved() ) {
			event.preventDefault();
			event.returnValue = '';
		}
	} );

	// 換內容類型、勾選就直接重新列，不用再按搜尋。下面有改了還沒存的，先問。
	document.querySelectorAll( '[data-ys-mcp-autosubmit]' ).forEach( function ( input ) {
		input.addEventListener( 'change', function () {
			if ( anyUnsaved() && ! window.confirm( i18n.leave ) ) {
				input.form.reset();
				return;
			}
			savedForms.clear();
			input.form.submit();
		} );
	} );

	/* ───── 表單 ───── */

	document.querySelectorAll( 'form[data-ys-mcp-form]' ).forEach( function ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			var sent = snapshot( form );
			var button = form.querySelector( 'button[type="submit"]' );
			if ( button ) {
				button.disabled = true;
			}
			setStatus( form, i18n.saving );
			post( form.getAttribute( 'data-ys-mcp-form' ), formBody( form ) )
				.then( function ( res ) {
					var data = res && res.data ? res.data : {};
					if ( ! res || ! res.success ) {
						setStatus( form, data.message || i18n.failed, true );
						return;
					}
					// 存的是送出去的那份；存的途中又改的還是算沒存。
					if ( savedForms.has( form ) ) {
						savedForms.set( form, sent );
						form.toggleAttribute( 'data-ys-mcp-dirty', isUnsaved( form ) );
					}
					setStatus( form, data.message || i18n.saved );
					if ( form.hasAttribute( 'data-ys-mcp-keyform' ) ) {
						// 建立代理（系統設定）：金鑰只在金鑰視窗顯示；關掉視窗後重新整理，列表才有新代理。
						showKeyModal( data, button, { next: true, reload: true } );
						form.reset();
						return;
					}
					if ( form.hasAttribute( 'data-ys-mcp-redirect' ) && data.next ) {
						window.setTimeout( function () {
							window.location.href = data.next;
						}, 900 );
					} else if ( form.hasAttribute( 'data-ys-mcp-reload' ) ) {
						window.setTimeout( function () {
							window.location.reload();
						}, 900 );
					}
				} )
				.catch( function () {
					setStatus( form, i18n.failed, true );
				} )
				.finally( function () {
					if ( button ) {
						button.disabled = false;
					}
				} );
		} );
	} );

	/* ───── 動作按鈕（啟用、停用、撤銷、重新產生、刪除、核准、拒絕）───── */

	document.querySelectorAll( 'button[data-ys-mcp-action]' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			var confirmText = button.getAttribute( 'data-confirm' );
			if ( confirmText && ! window.confirm( confirmText ) ) {
				return;
			}
			var body = new FormData();
			// 按過確認對話框的動作帶 confirm=1（刪除專用帳號等要伺服器端再看到確認）。
			if ( confirmText ) {
				body.append( 'confirm', '1' );
			}
			var promptText = button.getAttribute( 'data-ys-mcp-prompt' );
			if ( promptText ) {
				var note = window.prompt( promptText, '' );
				if ( null === note ) {
					return;
				}
				body.append( 'note', note );
			}
			Array.prototype.forEach.call( button.attributes, function ( attr ) {
				if ( 0 === attr.name.indexOf( 'data-' ) && 0 !== attr.name.indexOf( 'data-ys-mcp' ) && 'data-confirm' !== attr.name ) {
					body.append( attr.name.slice( 5 ), attr.value );
				}
			} );
			var host = button.closest( '.ys-admin-actions, .ys-mcp-decide' ) || button.parentNode;
			button.disabled = true;
			setStatus( host, i18n.saving );
			post( button.getAttribute( 'data-ys-mcp-action' ), body )
				.then( function ( res ) {
					var data = res && res.data ? res.data : {};
					if ( ! res || ! res.success ) {
						setStatus( host, data.message || i18n.failed, true );
						button.disabled = false;
						return;
					}
					setStatus( host, data.message || i18n.saved );
					// 批次（刪除全部已撤銷）有沒處理的：留著訊息讓人看原因，不自動重新整理。
					if ( data.failed > 0 ) {
						setStatus( host, data.message + '重新整理頁面看最新狀態。', true );
						button.disabled = false;
						return;
					}
					if ( button.hasAttribute( 'data-ys-mcp-keyaction' ) ) {
						// 重新產生／產生金鑰：金鑰只在金鑰視窗顯示；關掉視窗後重新整理（金鑰前綴、按鈕文字跟著更新）。
						button.disabled = false;
						showKeyModal( data, button, { reload: true } );
						return;
					}
					window.setTimeout( function () {
						if ( data.next ) {
							window.location.href = data.next;
						} else {
							window.location.reload();
						}
					}, 700 );
				} )
				.catch( function () {
					setStatus( host, i18n.failed, true );
					button.disabled = false;
				} );
		} );
	} );

	/* ───── 批次操作（1.2.2，全站的代理）：表格勾選＋操作下拉＋套用 ───── */

	var BULK_CONFIRM = {
		disable: '停用勾選的 %d 個代理？金鑰暫停、OAuth 連線撤銷、還沒用掉的核准單關閉。',
		enable: '啟用勾選的 %d 個代理？',
		revoke: '撤銷勾選的 %d 個代理？金鑰與 OAuth 連線永久失效、不能再啟用。',
		'delete': '刪除勾選的 %d 個代理與它們的授權？啟用中的不會刪（要先停用或撤銷）；稽核紀錄保留。這個動作不能復原。'
	};

	document.querySelectorAll( 'form[data-ys-mcp-bulk]' ).forEach( function ( form ) {
		var table = document.getElementById( form.getAttribute( 'data-ys-mcp-bulk-table' ) || '' );
		var all = table ? table.querySelector( '[data-ys-mcp-bulk-all]' ) : null;
		var count = form.querySelector( '[data-ys-mcp-bulk-count]' );
		function items() {
			return table ? Array.prototype.slice.call( table.querySelectorAll( '[data-ys-mcp-bulk-item]' ) ) : [];
		}
		function picked() {
			return items().filter( function ( box ) {
				return box.checked;
			} );
		}
		function refresh() {
			var list = items();
			var n = picked().length;
			if ( count ) {
				count.textContent = '已勾選 ' + n + ' 個';
			}
			if ( all ) {
				all.checked = list.length > 0 && n === list.length;
				all.indeterminate = n > 0 && n < list.length;
			}
		}
		if ( all ) {
			all.addEventListener( 'change', function () {
				items().forEach( function ( box ) {
					box.checked = all.checked;
				} );
				refresh();
			} );
		}
		items().forEach( function ( box ) {
			box.addEventListener( 'change', refresh );
		} );
		refresh();
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			var host = form.querySelector( '.ys-admin-actions' ) || form;
			var op = form.querySelector( 'select[name="op"]' ).value;
			var list = picked();
			if ( ! op ) {
				setStatus( host, '請選擇要做的操作。', true );
				return;
			}
			if ( 0 === list.length ) {
				setStatus( host, '請先勾選代理。', true );
				return;
			}
			if ( ! window.confirm( ( BULK_CONFIRM[ op ] || '' ).replace( '%d', String( list.length ) ) ) ) {
				return;
			}
			var body = new FormData();
			body.append( 'op', op );
			list.forEach( function ( box ) {
				body.append( 'agent_ids[]', box.value );
			} );
			var button = form.querySelector( 'button[type="submit"]' );
			button.disabled = true;
			setStatus( host, i18n.saving );
			post( form.getAttribute( 'data-ys-mcp-bulk' ), body )
				.then( function ( res ) {
					var data = res && res.data ? res.data : {};
					if ( ! res || ! res.success ) {
						setStatus( host, data.message || i18n.failed, true );
						button.disabled = false;
						return;
					}
					// 全部成功就重新整理；有沒處理的留著訊息，讓人看完原因（列表要重新整理才會更新）。
					if ( data.failed > 0 ) {
						setStatus( host, data.message + '重新整理頁面看最新狀態。', true );
						button.disabled = false;
						return;
					}
					setStatus( host, data.message || i18n.saved );
					window.setTimeout( function () {
						window.location.reload();
					}, 900 );
				} )
				.catch( function () {
					setStatus( host, i18n.failed, true );
					button.disabled = false;
				} );
		} );
	} );

	// 長內容收合（核准列表的摘要、核准單一般列的值）：先加中央樣式的 ysca-line-clamp-3 量一次，
	// 真的超過三行才留著並顯示「展開」按鈕；量不到高度（scrollHeight 沒有比框高）就拿掉，內容照樣全部顯示。
	var CLAMP = 'ysca-line-clamp-3';
	function clampLong( root ) {
		root.querySelectorAll( '[data-ys-mcp-clamp]' ).forEach( function ( box ) {
			var toggle = box.nextElementSibling;
			if ( box.hasAttribute( 'data-ys-mcp-clamp-ready' ) || ! toggle || ! toggle.hasAttribute( 'data-ys-mcp-clamp-toggle' ) ) {
				return;
			}
			box.setAttribute( 'data-ys-mcp-clamp-ready', '1' );
			box.classList.add( CLAMP );
			if ( box.scrollHeight <= box.clientHeight + 1 ) {
				box.classList.remove( CLAMP );
				return;
			}
			toggle.hidden = false;
			toggle.addEventListener( 'click', function () {
				var expanded = ! box.classList.toggle( CLAMP );
				toggle.textContent = expanded ? ( i18n.collapse || '收合' ) : ( i18n.expand || '展開' );
				toggle.setAttribute( 'aria-expanded', expanded ? 'true' : 'false' );
			} );
		} );
	}
	clampLong( document );

	// 核准單展開時才讀內容（列表只有摘要）。伺服器回的 html 已全部跳脫。個人頁的單用 data-ys-mcp-detail-action 指定動作。
	// 1.2.2：內容放在這列下面橫跨整張表的那一列（data-ys-mcp-detail-row 指向它），收合時藏起來。
	document.querySelectorAll( 'details[data-ys-mcp-detail]' ).forEach( function ( details ) {
		var row = document.getElementById( details.getAttribute( 'data-ys-mcp-detail-row' ) || '' );
		details.addEventListener( 'toggle', function () {
			if ( row ) {
				row.hidden = ! details.open;
				details.closest( 'tr' ).classList.toggle( 'is-expanded', details.open );
			}
			if ( ! details.open || details.hasAttribute( 'data-ys-mcp-loaded' ) || details.hasAttribute( 'data-ys-mcp-loading' ) ) {
				return;
			}
			var target = ( row || details ).querySelector( '[data-ys-mcp-detail-body]' );
			if ( ! target ) {
				return;
			}
			details.setAttribute( 'data-ys-mcp-loading', '1' );
			target.textContent = i18n.loading || '讀取中…';
			var body = new FormData();
			body.append( 'approval_id', details.getAttribute( 'data-ys-mcp-detail' ) );
			post( details.getAttribute( 'data-ys-mcp-detail-action' ) || 'ys_mcp_approval_detail', body )
				.then( function ( res ) {
					var data = res && res.data ? res.data : {};
					if ( ! res || ! res.success || 'string' !== typeof data.html ) {
						target.textContent = data.message || i18n.failed;
						return;
					}
					target.innerHTML = data.html;
					details.setAttribute( 'data-ys-mcp-loaded', '1' );
					clampLong( target );
				} )
				.catch( function () {
					target.textContent = i18n.failed;
				} )
				.finally( function () {
					details.removeAttribute( 'data-ys-mcp-loading' );
				} );
		} );
	} );

	/* ───── 建立／編輯連線（個人頁「我的連線」的彈窗，partials/connect-modal.php）───── */

	( function () {
		var modal = document.querySelector( '[data-ys-mcp-modal="connect"]' );
		var form = modal && modal.querySelector( 'form[data-ys-mcp-connform]' );
		if ( ! form ) {
			return;
		}
		var ORDER = [ 'client', 'basic', 'grants', 'done' ];
		var pickerEl = form.querySelector( '[data-ys-mcp-grant-picker]' );
		var picker = pickerEl ? pickers.get( pickerEl ) : null;
		var title = modal.querySelector( '[data-ys-mcp-modal-title]' );
		var nameInput = form.querySelector( 'input[name="name"]' );
		var state = { mode: 'create', step: 'client', done: false, busy: false, autoName: '' };

		function panel( step ) {
			return form.querySelector( '[data-ys-mcp-cpanel="' + step + '"]' );
		}
		function field( name ) {
			return form.querySelector( '[name="' + name + '"]' );
		}
		function picked() {
			return form.querySelector( 'input[name="client"]:checked' );
		}

		function go( step ) {
			state.step = step;
			var at = ORDER.indexOf( step );
			ORDER.forEach( function ( key ) {
				panel( key ).hidden = key !== step;
			} );
			var n = 0;
			form.querySelectorAll( '[data-ys-mcp-cstep]' ).forEach( function ( item ) {
				var key = item.getAttribute( 'data-ys-mcp-cstep' );
				var k = ORDER.indexOf( key );
				// 編輯只有「基本資料」「選擇權限」兩步。
				item.hidden = 'edit' === state.mode && ( 'client' === key || 'done' === key );
				if ( ! item.hidden ) {
					n++;
					item.querySelector( '[data-ys-mcp-cstep-no]' ).textContent = String( n );
				}
				item.classList.toggle( 'is-done', k < at );
				item.classList.toggle( 'is-active', k === at );
				item.classList.toggle( 'is-pending', k > at );
				if ( k === at ) {
					item.setAttribute( 'aria-current', 'step' );
				} else {
					item.removeAttribute( 'aria-current' );
				}
			} );
			focusInto( modal, panel( step ).querySelector( '.ysca-wizard__panel-title' ) );
			modal.querySelector( '.ysca-modal' ).scrollTop = 0; // 手機：從上一步的底部過來時，也看得到這一步的開頭（金鑰只顯示一次）。
		}

		function prepare( mode ) {
			form.reset();
			clearSecrets( modal );
			form.querySelectorAll( '[data-ys-mcp-status]' ).forEach( function ( status ) {
				status.textContent = '';
				status.classList.remove( 'is-error' );
			} );
			state.mode = mode;
			state.done = false;
			state.busy = false;
			state.autoName = '';
			field( 'agent_id' ).value = '';
			form.querySelector( '[data-ys-mcp-tighten-note]' ).hidden = true;
			form.querySelector( '[data-ys-mcp-hosted-only]' ).hidden = true;
			form.querySelector( '[data-ys-mcp-advanced]' ).open = false;
			form.querySelectorAll( '[data-ys-mcp-create-only]' ).forEach( function ( node ) {
				node.hidden = 'create' !== mode;
			} );
			form.querySelectorAll( '[data-ys-mcp-edit-only]' ).forEach( function ( node ) {
				node.hidden = 'edit' !== mode;
			} );
			if ( picker ) {
				picker.reset();
			}
		}

		function validBasic() {
			var exp = field( 'expires_at' );
			if ( '' === nameInput.value.trim() ) {
				nameInput.value = '';
				setStatus( panel( 'basic' ), '請填名稱。', true );
				nameInput.reportValidity();
				nameInput.focus();
				return false;
			}
			if ( exp && ! exp.checkValidity() ) {
				form.querySelector( '[data-ys-mcp-advanced]' ).open = true;
				exp.reportValidity();
				return false;
			}
			setStatus( panel( 'basic' ), '' );
			return true;
		}

		function next() {
			if ( state.done || state.busy ) {
				return;
			}
			if ( 'client' === state.step ) {
				if ( ! picked() ) {
					setStatus( panel( 'client' ), '請先選你要用的 AI。', true );
					form.querySelector( 'input[name="client"]' ).focus();
					return;
				}
				go( 'basic' );
			} else if ( 'basic' === state.step && validBasic() ) {
				go( 'grants' );
			}
		}

		function body() {
			var data = new FormData();
			[ 'name', 'description', 'expires_at', 'ip_allowlist' ].forEach( function ( name ) {
				var input = field( name );
				data.append( name, input ? input.value : '' );
			} );
			if ( picker ) {
				picker.serialize( data );
			}
			return data;
		}

		// 建立：名稱、說明、到期、IP、用戶端與權限一次送出；成功後顯示連線資訊（金鑰只在這一步，關窗就清掉）。
		function create() {
			var client = picked();
			if ( ! client ) {
				go( 'client' );
				return;
			}
			if ( '' === nameInput.value.trim() ) {
				go( 'basic' );
				validBasic();
				return;
			}
			var host = panel( 'grants' );
			var button = host.querySelector( '[data-ys-mcp-ccreate]' );
			var data = body();
			data.append( 'client', client.value );
			state.busy = true;
			button.disabled = true;
			setStatus( host, i18n.saving );
			post( 'ys_mcp_connect_agent_create', data )
				.then( function ( res ) {
					var result = res && res.data ? res.data : {};
					if ( ! res || ! res.success ) {
						setStatus( host, result.message || i18n.failed, true );
						return;
					}
					state.done = true;
					setStatus( host, '' );
					modal.setAttribute( 'data-ys-mcp-reload-on-close', '1' );
					fillInfo( modal, result );
					narrowGuide( panel( 'done' ), [ CLIENT_PANEL[ result.client ] || 'other' ], result.key ? 'key' : 'oauth' );
					go( 'done' );
				} )
				.catch( function () {
					setStatus( host, i18n.failed, true );
				} )
				.finally( function () {
					state.busy = false;
					button.disabled = false;
				} );
		}

		// 編輯：兩步都能儲存；基本資料與權限一起送（with_grants=1），成功後重新整理列表。
		function save() {
			if ( state.busy || 'edit' !== state.mode ) {
				return;
			}
			if ( 'basic' !== state.step && '' === nameInput.value.trim() ) {
				go( 'basic' );
			}
			if ( ! validBasic() ) {
				return;
			}
			var host = panel( state.step );
			var buttons = form.querySelectorAll( '[data-ys-mcp-csave]' );
			var data = body();
			data.append( 'agent_id', field( 'agent_id' ).value );
			data.append( 'with_grants', '1' );
			state.busy = true;
			buttons.forEach( function ( button ) {
				button.disabled = true;
			} );
			setStatus( host, i18n.saving );
			post( 'ys_mcp_connect_agent_update', data )
				.then( function ( res ) {
					var result = res && res.data ? res.data : {};
					if ( ! res || ! res.success ) {
						setStatus( host, result.message || i18n.failed, true );
						state.busy = false;
						buttons.forEach( function ( button ) {
							button.disabled = false;
						} );
						return;
					}
					setStatus( host, result.message || i18n.saved );
					window.setTimeout( function () {
						window.location.reload();
					}, 900 );
				} )
				.catch( function () {
					setStatus( host, i18n.failed, true );
					state.busy = false;
					buttons.forEach( function ( button ) {
						button.disabled = false;
					} );
				} );
		}

		// 選了 AI：名稱還沒填（或還是上次自動帶的）就帶預設名稱；從自己的伺服器連過來的用戶端（data-ys-mcp-hosted：ChatGPT、claude.ai）
		// 提醒 IP 白名單要留空。Codex 也是 OAuth，但從使用者的電腦連線，不提醒（1.0.0）。
		form.addEventListener( 'change', function ( event ) {
			var radio = event.target;
			if ( ! radio.matches( 'input[name="client"]' ) ) {
				return;
			}
			var name = radio.getAttribute( 'data-ys-mcp-default-name' ) || '';
			if ( '' === nameInput.value.trim() || nameInput.value === state.autoName ) {
				nameInput.value = name;
				state.autoName = name;
			}
			form.querySelector( '[data-ys-mcp-hosted-only]' ).hidden = '1' !== radio.getAttribute( 'data-ys-mcp-hosted' );
			setStatus( panel( 'client' ), '' );
		} );

		form.addEventListener( 'click', function ( event ) {
			if ( event.target.closest( '[data-ys-mcp-cnext]' ) ) {
				next();
			} else if ( event.target.closest( '[data-ys-mcp-cprev]' ) ) {
				if ( ! state.done && ! state.busy ) {
					go( 'grants' === state.step ? 'basic' : 'client' );
				}
			} else if ( event.target.closest( '[data-ys-mcp-csave]' ) ) {
				save();
			}
		} );

		// 在輸入框按 Enter：建立時等於「下一步」（最後一步才建立），編輯時等於「儲存」。
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			if ( state.done || state.busy ) {
				return;
			}
			if ( 'edit' === state.mode ) {
				save();
			} else if ( 'grants' !== state.step ) {
				next();
			} else {
				create();
			}
		} );

		document.querySelectorAll( '[data-ys-mcp-open="connect"]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				prepare( 'create' );
				title.textContent = '建立連線';
				showModal( modal, button );
				go( 'client' );
			} );
		} );

		document.querySelectorAll( '[data-ys-mcp-edit]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var data;
				try {
					data = JSON.parse( button.getAttribute( 'data-ys-mcp-edit' ) || '{}' );
				} catch ( e ) {
					return;
				}
				if ( ! data || ! data.id ) {
					return;
				}
				prepare( 'edit' );
				title.textContent = '編輯連線：' + ( data.name || '' );
				field( 'agent_id' ).value = String( data.id );
				nameInput.value = data.name || '';
				field( 'description' ).value = data.description || '';
				field( 'expires_at' ).value = data.expires || '';
				field( 'ip_allowlist' ).value = data.ip || '';
				form.querySelector( '[data-ys-mcp-tighten-note]' ).hidden = ! data.tighten;
				// 編輯時不知道是哪個 AI：不用金鑰的連線照舊顯示（提醒文字只講 ChatGPT、claude.ai）。
				form.querySelector( '[data-ys-mcp-hosted-only]' ).hidden = ! data.keyless;
				form.querySelector( '[data-ys-mcp-advanced]' ).open = !! ( data.expires || data.ip || data.tighten );
				if ( picker ) {
					picker.apply( data.grants && 'object' === typeof data.grants ? data.grants : {} );
				}
				showModal( modal, button );
				go( 'basic' );
			} );
		} );
	}() );

	/* ───── 專用帳號精靈 ───── */

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( undefined !== text ) {
			node.textContent = text;
		}
		return node;
	}

	function renderPreview( target, data ) {
		target.textContent = '';
		var summary = el( 'p' );
		summary.appendChild( document.createTextNode( '權限範圍：' ) );
		summary.appendChild( el( 'strong', '', data.summary || '' ) );
		target.appendChild( summary );
		target.appendChild( el( 'p', '', '專用帳號用得到的工具：' + ( data.usable || 0 ) + ' 個' + ( data.third_party ? '（其中第三方外掛的 ' + data.third_party + ' 個）' : '' ) + '。' ) );
		target.appendChild( el( 'p', 'ysca-field__label', '加在帳號上的能力（每個能力都列出是哪個工具要用）' ) );
		var caps = Array.isArray( data.caps ) ? data.caps : [];
		var reasons = data.reasons && 'object' === typeof data.reasons ? data.reasons : {};
		if ( caps.length ) {
			var capList = el( 'ul', 'ys-mcp-notes' );
			caps.forEach( function ( cap ) {
				var li = el( 'li' );
				li.appendChild( el( 'code', '', cap ) );
				if ( reasons[ cap ] ) {
					li.appendChild( document.createTextNode( '：' + reasons[ cap ] ) );
				}
				capList.appendChild( li );
			} );
			var capFold = el( 'details', 'ys-mcp-fold' );
			capFold.appendChild( el( 'summary', '', caps.length + ' 個能力' ) );
			capFold.appendChild( capList );
			target.appendChild( capFold );
			var missing = Array.isArray( data.missing ) ? data.missing : [];
			if ( missing.length ) {
				var warn = el( 'div', 'ys-admin-note ys-admin-note--warning' );
				warn.appendChild( el( 'p', '', '你自己沒有這些能力，不能交給專用帳號，建立會被拒絕：' + missing.join( '、' ) ) );
				target.appendChild( warn );
			}
		} else {
			target.appendChild( el( 'p', 'ysca-field__hint', '不需要額外能力（只有「閱讀」）。' ) );
		}
		var unusable = Array.isArray( data.unusable ) ? data.unusable : [];
		if ( unusable.length ) {
			var note = el( 'div', 'ys-admin-note ys-admin-note--warning' );
			note.appendChild( el( 'p', '', unusable.length + ' 個工具專用帳號用不到（需要的權限不能給專用帳號，例如 manage_options），不會授權。' ) );
			// 清單可能有幾十列：收在折疊框裡，要看再展開。
			var fold = el( 'details', 'ys-mcp-fold' );
			fold.appendChild( el( 'summary', '', '看是哪些工具' ) );
			var ul = el( 'ul', 'ys-mcp-notes' );
			unusable.slice( 0, 50 ).forEach( function ( row ) {
				ul.appendChild( el( 'li', '', row.tool + '：' + row.reason ) );
			} );
			if ( unusable.length > 50 ) {
				ul.appendChild( el( 'li', '', '…還有 ' + ( unusable.length - 50 ) + ' 個' ) );
			}
			fold.appendChild( ul );
			note.appendChild( fold );
			target.appendChild( note );
		}
	}

	document.querySelectorAll( 'form[data-ys-mcp-wizard]' ).forEach( function ( form ) {
		var step = 1;
		var done = false;
		var submit = form.querySelector( '[data-ys-mcp-wizard-submit]' );
		var previewBody = form.querySelector( '[data-ys-mcp-wizard-preview-body]' );

		function go( n ) {
			step = n;
			form.querySelectorAll( '[data-ys-mcp-wizard-panel]' ).forEach( function ( panel ) {
				panel.hidden = String( n ) !== panel.getAttribute( 'data-ys-mcp-wizard-panel' );
			} );
			form.querySelectorAll( '[data-ys-mcp-wizard-step]' ).forEach( function ( item ) {
				var k = parseInt( item.getAttribute( 'data-ys-mcp-wizard-step' ), 10 );
				item.classList.toggle( 'is-done', k < n );
				item.classList.toggle( 'is-active', k === n );
				item.classList.toggle( 'is-pending', k > n );
				if ( k === n ) {
					item.setAttribute( 'aria-current', 'step' );
				} else {
					item.removeAttribute( 'aria-current' );
				}
			} );
			var title = form.querySelector( '[data-ys-mcp-wizard-panel="' + n + '"] .ysca-wizard__panel-title' );
			if ( title ) {
				title.setAttribute( 'tabindex', '-1' );
				title.focus( { preventScroll: true } );
			}
		}

		function scopeEmpty() {
			return ! form.querySelector( 'input[data-ys-mcp-preset]:checked, input[data-ys-mcp-tool]:checked' );
		}

		function preview( panel ) {
			if ( scopeEmpty() ) {
				setStatus( panel, '請至少選一個預設組合或一個工具。', true );
				return;
			}
			setStatus( panel, i18n.loading || '讀取中…' );
			var body = new FormData();
			form.querySelectorAll( 'input[data-ys-mcp-preset]:checked, input[data-ys-mcp-tool]:checked:not(:disabled)' ).forEach( function ( box ) {
				body.append( box.name, box.value );
			} );
			post( 'ys_mcp_wizard_preview', body ).then( function ( res ) {
				var data = res && res.data ? res.data : {};
				if ( ! res || ! res.success ) {
					setStatus( panel, data.message || i18n.failed, true );
					return;
				}
				setStatus( panel, '' );
				renderPreview( previewBody, data );
				if ( submit ) {
					submit.disabled = ! data.usable;
				}
				if ( ! data.usable ) {
					setStatus( form.querySelector( '[data-ys-mcp-wizard-panel="3"]' ), '這個範圍裡沒有專用帳號用得到的工具，請回上一步調整。', true );
				}
				go( 3 );
			} ).catch( function () {
				setStatus( panel, i18n.failed, true );
			} );
		}

		form.addEventListener( 'click', function ( event ) {
			var next = event.target.closest( '[data-ys-mcp-wizard-next]' );
			var prev = event.target.closest( '[data-ys-mcp-wizard-prev]' );
			if ( prev && ! done ) {
				go( Math.max( 1, step - 1 ) );
				return;
			}
			if ( ! next || done ) {
				return;
			}
			var panel = next.closest( '[data-ys-mcp-wizard-panel]' );
			if ( 1 === step ) {
				var login = form.querySelector( 'input[name="login"]' );
				if ( login && ! login.reportValidity() ) {
					return;
				}
				go( 2 );
				return;
			}
			if ( next.hasAttribute( 'data-ys-mcp-wizard-preview' ) ) {
				preview( panel );
			}
		} );

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			if ( done ) {
				return;
			}
			if ( 3 !== step ) {
				var current = form.querySelector( '[data-ys-mcp-wizard-panel="' + step + '"] [data-ys-mcp-wizard-next]' );
				if ( current ) {
					current.click();
				}
				return;
			}
			var panel = form.querySelector( '[data-ys-mcp-wizard-panel="3"]' );
			submit.disabled = true;
			setStatus( panel, i18n.saving );
			var body = new FormData();
			[ 'login', 'display_name', 'agent_name' ].forEach( function ( name ) {
				var input = form.querySelector( 'input[name="' + name + '"]' );
				body.append( name, input ? input.value : '' );
			} );
			form.querySelectorAll( 'input[data-ys-mcp-preset]:checked, input[data-ys-mcp-tool]:checked:not(:disabled)' ).forEach( function ( box ) {
				body.append( box.name, box.value );
			} );
			post( 'ys_mcp_quick_wizard', body ).then( function ( res ) {
				var data = res && res.data ? res.data : {};
				if ( ! res || ! res.success ) {
					setStatus( panel, data.message || i18n.failed, true );
					submit.disabled = false;
					return;
				}
				done = true;
				setStatus( panel, '' );
				go( 4 );
				// 金鑰在金鑰視窗顯示；關掉視窗後焦點回到「完成」這一步。
				showKeyModal( data, null, { next: true } );
			} ).catch( function () {
				setStatus( panel, i18n.failed, true );
				submit.disabled = false;
			} );
		} );
	} );

	/* ───── 手機上放不下的表格：一列一塊（樣式是 .ys-mcp-stack）─────
	 * 寬度 782px 以下、而且表格比外框寬才改；第一欄當標題，其餘每一格前面寫表頭的欄名。沒有 JavaScript 時照舊左右捲。
	 * 核准單、自訂欄位有自己的窄螢幕寫法，不碰。
	 *
	 * 1.7.2：表頭可以標 data-ys-mcp-side（跟標題同一行，放在右邊）、data-ys-mcp-act（按鈕，不寫欄名）。
	 * data-ys-mcp-pick（勾選欄）不當標題也不寫欄名。表格的 data-ys-mcp-more 是「更多資料」要改寫的字。
	 * 表格有 .ys-mcp-brief 時，手機上先顯示標題、side、act 和標 data-ys-mcp-keep 的欄，其餘收在「更多資料」裡。
	 */
	var narrow = window.matchMedia( '(max-width: 782px)' );

	function labelCells( table ) {
		var brief = table.classList.contains( 'ys-mcp-brief' );
		var labelled = table.classList.contains( 'ys-mcp-approvals' ); // 核准單的欄名由模板寫。
		var heads = Array.prototype.map.call( table.querySelectorAll( ':scope > thead > tr:last-child > th' ), function ( th ) {
			return {
				text: th.hasAttribute( 'data-ys-mcp-pick' ) || th.querySelector( '.screen-reader-text, input' ) ? '' : th.textContent.trim(),
				side: th.hasAttribute( 'data-ys-mcp-side' ),
				act: th.hasAttribute( 'data-ys-mcp-act' ),
				keep: th.hasAttribute( 'data-ys-mcp-keep' )
			};
		} );
		var title = heads.findIndex( function ( head ) {
			return '' !== head.text;
		} );
		table.querySelectorAll( ':scope > tbody > tr:not(.ys-mcp-detail-row)' ).forEach( function ( row ) {
			var at = 0;
			var more = null !== row.querySelector( '.ys-mcp-grants__desc' );
			Array.prototype.forEach.call( row.children, function ( cell ) {
				var head = heads[ at ] || {};
				var first = at === title;
				at += cell.colSpan;
				if ( first ) {
					cell.classList.add( 'ys-mcp-cell-title' );
				}
				if ( 1 !== cell.colSpan || first || ! head.text || cell.classList.contains( 'ys-mcp-morecell' ) ) {
					return;
				}
				if ( head.side || head.act ) {
					cell.classList.add( head.side ? 'ys-mcp-cell-side' : 'ys-mcp-cell-act' );
					return;
				}
				if ( ! labelled ) {
					cell.setAttribute( 'data-label', head.text );
				}
				if ( brief && ! head.keep ) {
					cell.classList.add( 'ys-mcp-cell-extra' );
					more = true;
				}
			} );
			if ( more && ! row.querySelector( ':scope > .ys-mcp-morecell' ) ) {
				addMore( row, table.getAttribute( 'data-ys-mcp-more' ) || i18n.more );
			}
		} );
	}

	/** 列表的一列尾端加「更多資料」（桌機的表格由樣式藏起來）。 */
	function addMore( row, label ) {
		var cell = document.createElement( 'td' );
		var button = document.createElement( 'button' );
		cell.className = 'ys-mcp-morecell';
		button.type = 'button';
		button.className = 'ys-mcp-more';
		button.textContent = label;
		button.setAttribute( 'aria-expanded', 'false' );
		button.addEventListener( 'click', function () {
			button.setAttribute( 'aria-expanded', row.classList.toggle( 'is-more' ) ? 'true' : 'false' );
		} );
		cell.appendChild( button );
		row.appendChild( cell );
	}

	function fitTables() {
		document.querySelectorAll( '.ys-mcp-page .ys-admin-table-frame > table' ).forEach( function ( table ) {
			var frame = table.parentNode;
			if ( table.matches( '.ys-mcp-approvals, .ys-mcp-fields__table' ) ) {
				return;
			}
			table.classList.remove( 'ys-mcp-stack' );
			if ( narrow.matches && frame.clientWidth > 0 && frame.scrollWidth > frame.clientWidth + 1 ) {
				labelCells( table );
				table.classList.add( 'ys-mcp-stack' );
			}
		} );
	}

	document.querySelectorAll( '.ys-mcp-approvals' ).forEach( labelCells );

	/* 一頁分成幾塊，一次看一塊（1.7.2：編輯連線）。目前這塊記在網址 # 後面，重新整理還在同一塊。 */
	document.querySelectorAll( '[data-ys-mcp-parts]' ).forEach( function ( bar ) {
		var tabs = Array.from( bar.querySelectorAll( '[data-ys-mcp-part-tab]' ) );
		function show( tab, focus ) {
			var name = tab.getAttribute( 'data-ys-mcp-part-tab' );
			tabs.forEach( function ( item ) {
				var on = item === tab;
				item.classList.toggle( 'is-active', on );
				item.setAttribute( 'aria-selected', on ? 'true' : 'false' );
				item.setAttribute( 'tabindex', on ? '0' : '-1' );
			} );
			document.querySelectorAll( '[data-ys-mcp-part]' ).forEach( function ( part ) {
				part.hidden = name !== part.getAttribute( 'data-ys-mcp-part' );
			} );
			if ( focus ) {
				window.history.replaceState( null, '', '#' + name );
				tab.focus();
			}
			fitTables(); // 收起來的時候量不到裡面表格的寬度。
		}
		function current() {
			return tabs.find( function ( tab ) {
				return '#' + tab.getAttribute( 'data-ys-mcp-part-tab' ) === window.location.hash;
			} );
		}
		bar.hidden = false;
		show( current() || tabs[ 0 ], false );
		bar.addEventListener( 'click', function ( event ) {
			var tab = event.target.closest( '[data-ys-mcp-part-tab]' );
			if ( tab ) {
				show( tab, true );
			}
		} );
		tabKeys( bar, function ( tab ) {
			show( tab, true );
		} );
		window.addEventListener( 'hashchange', function () {
			var tab = current(); // 不是分塊名稱（例如「跳至主要內容」）就留在原本那塊。
			if ( tab ) {
				show( tab, false );
			}
		} );
	} );

	/* 篩選列（1.7.2）：手機上只留搜尋框，其餘收在按鈕後面；有設定的條件就先打開。 */
	document.querySelectorAll( '[data-ys-mcp-filter-toggle]' ).forEach( function ( button ) {
		var form = button.closest( 'form' );
		var used = Array.prototype.some.call( form.querySelectorAll( '.ys-mcp-filterbar__more :is(select, input)' ), function ( field ) {
			return 'SELECT' === field.tagName ? field.selectedIndex > 0 : '' !== field.value;
		} );
		function toggle( on ) {
			form.classList.toggle( 'is-open', on );
			button.setAttribute( 'aria-expanded', on ? 'true' : 'false' );
		}
		form.classList.add( 'is-foldable' );
		toggle( used );
		button.addEventListener( 'click', function () {
			toggle( ! form.classList.contains( 'is-open' ) );
		} );
	} );

	var fitTimer = 0;
	fitTables();
	window.addEventListener( 'resize', function () {
		window.clearTimeout( fitTimer );
		fitTimer = window.setTimeout( fitTables, 150 );
	} );
	// 收合的區塊打開時才量得到裡面表格的寬度。
	document.addEventListener( 'toggle', function ( event ) {
		if ( event.target.querySelector && event.target.querySelector( '.ys-admin-table-frame > table' ) ) {
			fitTables();
		}
	}, true );

	/* ───── 複製 ───── */

	function fallbackCopy( text ) {
		var area = document.createElement( 'textarea' );
		area.value = text;
		area.setAttribute( 'readonly', '' );
		area.style.position = 'fixed';
		area.style.opacity = '0';
		document.body.appendChild( area );
		area.select();
		try {
			document.execCommand( 'copy' );
		} catch ( e ) {
			// 複製失敗時使用者可以手動選取。
		}
		document.body.removeChild( area );
		return Promise.resolve();
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-ys-mcp-copy]' );
		if ( ! button ) {
			return;
		}
		var target = document.querySelector( button.getAttribute( 'data-ys-mcp-copy' ) );
		if ( ! target ) {
			return;
		}
		// 複製了金鑰（或帶金鑰的設定範例）：關窗時不再追問。
		var modal = button.closest( '[data-ys-mcp-modal]' );
		if ( modal && modal.hasAttribute( 'data-ys-mcp-key-shown' ) && target.matches( '[data-ys-mcp-secret], [data-ys-mcp-snippet]' ) ) {
			modal.setAttribute( 'data-ys-mcp-key-copied', '1' );
		}
		var text = target.textContent || '';
		var done = navigator.clipboard && window.isSecureContext ? navigator.clipboard.writeText( text ).catch( function () {
			return fallbackCopy( text );
		} ) : fallbackCopy( text );
		var label = button.textContent;
		done.then( function () {
			button.textContent = i18n.copied || '已複製';
			window.setTimeout( function () {
				button.textContent = label;
			}, 1500 );
		} );
	} );
}() );
