/* global jQuery, wpcbData */
(function ($) {
	'use strict';

	var D = window.wpcbData || {};
	var I = D.i18n || {};

	// ---------------------------------------------------------------------
	// Low level AJAX
	// ---------------------------------------------------------------------

	function post(action, data, extra) {
		var payload = $.extend({ action: action, nonce: D.nonce }, data || {});
		var opts = $.extend({ url: D.ajaxUrl, method: 'POST', data: payload, timeout: 0 }, extra || {});
		return $.ajax(opts);
	}

	function ajaxFail(panel) {
		return function (jqXHR, textStatus) {
			var detail = '';
			if (jqXHR && jqXHR.status) { detail += ' (HTTP ' + jqXHR.status + ')'; }
			var body = jqXHR && jqXHR.responseText ? jqXHR.responseText : '';
			if (body) {
				try {
					var j = JSON.parse(body);
					if (j && j.data && j.data.message) { body = j.data.message; }
				} catch (e) { body = body.replace(/<[^>]*>/g, ' '); }
				body = body.replace(/\s+/g, ' ').trim();
				if (body) { detail += ': ' + body.substring(0, 400); }
			} else if (textStatus) { detail += ' (' + textStatus + ')'; }
			fail(panel, (I.genericError || 'Hata') + detail + ' — ayrıntı için Ayarlar > Hata Günlüğü.');
		};
	}

	// ---------------------------------------------------------------------
	// Session keep-alive
	//
	// A multi-GB transfer can outlive its page-load nonce (WordPress nonces
	// age out after ~12-24 h) or even the auth cookie. When that happens the
	// step endpoint stops firing and admin-ajax just returns "0", which the
	// old code surfaced as a fatal "HTTP 400" right at 99%. We instead mint a
	// fresh nonce on demand and, if even that fails (cookie truly gone), pause
	// gracefully and let the user resume after logging back in — no progress
	// is ever lost because the job state and the partial file live on disk.
	// ---------------------------------------------------------------------

	// Does this failure look like an expired login session rather than a
	// transient server hiccup? admin-ajax returns "0" (no handler ran) or "-1"
	// (nonce die) and may serve a login page; our guard returns 401/403.
	function looksLikeAuthLoss(jqXHR) {
		if (!jqXHR) { return false; }
		if (jqXHR.status === 401 || jqXHR.status === 403) { return true; }
		var body = (jqXHR.responseText || '').replace(/^﻿/, '').trim();
		if (body === '0' || body === '-1') { return true; }
		return /wp-login\.php|id="loginform"|name="log"/.test(body);
	}

	// admin-ajax serves HTTP 200 with a bare "0" body when no handler runs
	// (logged-out → the logged-in-only action never fires), or "-1" on a nonce
	// die. jQuery treats that as success, so the step .done() handlers must
	// catch it explicitly.
	function isAuthLossResponse(res) {
		return res === 0 || res === '0' || res === -1 || res === '-1';
	}

	// Shared auth-recovery for a stalled step: refresh the nonce and replay, or
	// pause for re-login if the cookie is gone. Returns true if it took over.
	function recoverAuth(action, data, panel, onState, authRetried) {
		if (authRetried) { authPause(panel); return; }
		$(panel).removeClass('wpcb-has-error');
		setMsg(panel, 'Oturum yenileniyor, devam ediliyor...');
		refreshNonce(function () {
			retryingStep(action, data, panel, onState, 0, true);
		}, function () { authPause(panel); });
	}

	// Fetch a fresh nonce. Sends NO nonce itself (the old one may be dead); it
	// rides on the auth cookie. onOk(true) on success; onFail() if the user is
	// no longer logged in.
	function refreshNonce(onOk, onFail) {
		$.ajax({ url: D.ajaxUrl, method: 'POST', data: { action: 'wpcb_ping' }, timeout: 30000 })
			.done(function (res) {
				if (res && res.success && res.data && res.data.nonce) {
					D.nonce = res.data.nonce;
					if (onOk) { onOk(); }
				} else if (onFail) {
					onFail();
				}
			})
			.fail(function () { if (onFail) { onFail(); } });
	}

	// Tell the user their session lapsed, without throwing away the job. The
	// resume banner's "Devam Et" button picks the job back up after re-login.
	function authPause(panel) {
		fail(panel, 'Oturum doğrulaması başarısız oldu (giriş süresi dolmuş olabilir). ' +
			'Lütfen YENİ bir sekmede WordPress yönetimine tekrar giriş yapın, sonra bu sayfadaki ' +
			'"Devam Et" düğmesine basın. İndirilen veriler KAYBOLMADI — işlem kaldığı yerden sürer.');
		checkActiveJob(true);
	}

	// ---------------------------------------------------------------------
	// Debug log viewer (Settings tab)
	// ---------------------------------------------------------------------

	function loadLog() {
		var $v = $('#wpcb-log-view');
		if (!$v.length) { return; }
		post('wpcb_get_log', {}).done(function (res) {
			if (res && res.success) { $v.text(res.data.log || '(günlük boş)'); }
		});
	}

	$(document).on('click', '#wpcb-log-refresh', loadLog);
	$(document).on('click', '#wpcb-log-clear', function () {
		post('wpcb_clear_log', {}).done(function () { $('#wpcb-log-view').text('(temizlendi)'); });
	});

	// ---------------------------------------------------------------------
	// Progress panel helpers
	// ---------------------------------------------------------------------

	function showPanel(sel) {
		$(sel).show();
		setBar(sel, 0);
		setMsg(sel, I.working || '...');
		$(sel).find('.wpcb-log').text('');
		$(sel).removeClass('wpcb-has-error');
	}

	function setBar(sel, pct) {
		$(sel).find('.wpcb-bar-inner').css('width', (pct || 0) + '%');
	}

	function setMsg(sel, msg) {
		$(sel).find('.wpcb-progress-msg').text(msg || '');
	}

	function setLog(sel, lines) {
		if (lines && lines.length) {
			$(sel).find('.wpcb-log').text(lines.join('\n'));
		}
	}

	function fail(sel, msg) {
		$(sel).addClass('wpcb-has-error');
		setMsg(sel, msg || (I.genericError || 'Hata'));
	}

	// ---------------------------------------------------------------------
	// Step runner
	// ---------------------------------------------------------------------

	function startJob(startAction, startData, stepAction, panel, onDone, nonceRetried) {
		showPanel(panel);
		var retryStart = function () {
			if (nonceRetried) { authPause(panel); return; }
			refreshNonce(function () {
				startJob(startAction, startData, stepAction, panel, onDone, true);
			}, function () { authPause(panel); });
		};
		post(startAction, startData).done(function (res) {
			if (isAuthLossResponse(res)) { retryStart(); return; }
			if (!res || !res.success) {
				fail(panel, res && res.data ? res.data.message : null);
				return;
			}
			handleState(res.data, stepAction, panel, onDone);
		}).fail(function (jqXHR, textStatus) {
			// A stale nonce can bite even on the very first call; refresh once
			// and retry before giving up.
			if (looksLikeAuthLoss(jqXHR)) { retryStart(); return; }
			ajaxFail(panel)(jqXHR, textStatus);
		});
	}

	/**
	 * POST a step, automatically retrying transient server hiccups
	 * (503/502/504/500/429/network) with exponential backoff. Each job step is
	 * resumable, so retrying the same step just continues where it left off.
	 */
	function retryingStep(action, data, panel, onState, attempt, authRetried) {
		attempt = attempt || 0;
		post(action, data).done(function (res) {
			if (isAuthLossResponse(res)) {
				recoverAuth(action, data, panel, onState, authRetried);
				return;
			}
			if (!res || !res.success) {
				fail(panel, res && res.data ? res.data.message : null);
				return;
			}
			onState(res.data);
		}).fail(function (jqXHR, textStatus) {
			// Expired login session: mint a fresh nonce and replay the SAME step
			// (every step is resumable, so nothing is lost). Only auto-recover
			// once per stall; if the nonce refresh itself fails the cookie is
			// gone, so pause and ask the user to log back in.
			if (looksLikeAuthLoss(jqXHR)) {
				recoverAuth(action, data, panel, onState, authRetried);
				return;
			}
			var status = jqXHR ? jqXHR.status : 0;
			var transient = (status === 0 || status === 429 || status === 500 || status === 502 || status === 503 || status === 504 || textStatus === 'timeout');
			if (transient && attempt < 15) {
				var delay = Math.min(30000, 1000 * Math.pow(2, Math.min(attempt, 5)));
				$(panel).removeClass('wpcb-has-error');
				setMsg(panel, 'Sunucu geçici olarak meşgul, yeniden deneniyor (' + (attempt + 1) + ')...');
				setTimeout(function () {
					retryingStep(action, data, panel, onState, attempt + 1, false);
				}, delay);
			} else {
				ajaxFail(panel)(jqXHR, textStatus);
			}
		});
	}

	function handleState(state, stepAction, panel, onDone) {
		if (panel === '#wpcb-backup-progress' && state && state.id) {
			$(panel).data('job-id', state.id);
			$('#wpcb-backup-cancel').show();
		}
		setBar(panel, state.percent);
		setMsg(panel, state.message);
		setLog(panel, state.log);

		if (state.phase === 'error') {
			fail(panel, state.error || state.message);
			return;
		}
		if (state.done) {
			setBar(panel, 100);
			if (panel === '#wpcb-backup-progress') { $('#wpcb-backup-cancel').hide(); }
			if (onDone) { onDone(state); }
			return;
		}
		// Next step, with retry on transient failures.
		retryingStep(stepAction, { id: state.id }, panel, function (next) {
			handleState(next, stepAction, panel, onDone);
		}, 0);
	}

	// ---------------------------------------------------------------------
	// Backup list rendering
	// ---------------------------------------------------------------------

	function refreshLists() {
		post('wpcb_list_backups', {}).done(function (res) {
			if (res && res.success) {
				renderList('#wpcb-backup-list', res.data.backups, 'backup');
				renderList('#wpcb-restore-list', res.data.backups, 'restore');
			}
		});
	}

	function renderList(sel, backups, mode) {
		var $tb = $(sel);
		if (!$tb.length) { return; }
		$tb.empty();

		if (!backups || !backups.length) {
			$tb.append($('<tr class="wpcb-empty"/>').append(
				$('<td colspan="5"/>').text('Henüz yedek yok.')
			));
			return;
		}

		$.each(backups, function (i, b) {
			var site = (b.manifest && b.manifest.site && b.manifest.site.home_url) ? b.manifest.site.home_url : '—';
			var $tr = $('<tr/>');
			$tr.append($('<td/>').append($('<code/>').text(b.file)));
			$tr.append($('<td/>').text(b.date));
			$tr.append($('<td/>').text(b.size_human));
			$tr.append($('<td/>').append($('<span class="wpcb-src"/>').text(site)));

			var $act = $('<td/>');
			if (mode === 'backup') {
				$act.append(btn('İndir', 'button', 'download', b.file));
				$act.append(' ');
				$act.append(btn('Taşıma Linki', 'button', 'migrate-link', b.file));
				$act.append(' ');
				$act.append(btn('Sil', 'button button-link-delete', 'delete', b.file));
			} else {
				$act.append(btn('Geri Yükle', 'button button-primary', 'restore', b.file));
			}
			$tr.append($act);
			$tb.append($tr);
		});
	}

	function btn(label, cls, action, file) {
		return $('<button type="button"/>')
			.addClass(cls)
			.attr('data-action', action)
			.attr('data-file', file)
			.text(label);
	}

	// ---------------------------------------------------------------------
	// Backup
	// ---------------------------------------------------------------------

	function collectComponents() {
		var c = [];
		$('.wpcb-component:checked').each(function () { c.push($(this).val()); });
		return c;
	}

	$(document).on('click', '#wpcb-backup-start', function () {
		var components = collectComponents();
		if (!components.length) {
			window.alert('En az bir bileşen seçin.');
			return;
		}
		$('#wpcb-backup-result').hide().empty();
		startJob('wpcb_backup_start',
			{ components: components, exclude: $('#wpcb-exclude').val() },
			'wpcb_backup_step',
			'#wpcb-backup-progress',
			function (state) {
				var r = state.result || {};
				var $res = $('#wpcb-backup-result');
				$res.empty().show();
				$res.append($('<p/>').html('<strong>✅ Yedek hazır:</strong> ').append($('<code/>').text(r.file)).append(' (' + (r.size_human || '') + ')'));
				if (r.scan_human) {
					$res.append($('<p class="description"/>').text('Taranan kaynak boyutu: ' + r.scan_human));
				}
				if (r.download_url) {
					$res.append($('<p/>').append(
						$('<a class="button button-primary"/>').attr('href', r.download_url).text('İndir')
					));
				}
				refreshLists();
			});
	});

	$(document).on('click', '#wpcb-backup-cancel', function () {
		var id = $('#wpcb-backup-progress').data('job-id');
		cancelBackup(id, function () {
			$('#wpcb-backup-progress').hide().removeData('job-id');
			$('#wpcb-backup-cancel').hide();
			$('#wpcb-backup-start').prop('disabled', false);
			refreshLists();
		});
	});

	// ---------------------------------------------------------------------
	// Clone: create migration package (full backup) + show pull link
	// ---------------------------------------------------------------------

	$(document).on('click', '#wpcb-clone-create', function () {
		var all = ['database', 'plugins', 'themes', 'uploads', 'others'];
		$('#wpcb-clone-result').hide().empty();
		startJob('wpcb_backup_start',
			{ components: all, exclude: '' },
			'wpcb_backup_step',
			'#wpcb-clone-progress',
			function (state) {
				var r = state.result || {};
				var $res = $('#wpcb-clone-result');
				$res.empty().show();
				$res.append($('<p/>').html('<strong>✅ Taşıma paketi hazır.</strong> Aşağıdaki bağlantıyı kopyalayın ve HEDEF sitenin "Bu siteye klonla" alanına yapıştırın:'));
				var $row = $('<p class="wpcb-link-row"/>');
				var $inp = $('<input type="text" readonly autocomplete="off" spellcheck="false" aria-label="Geçici taşıma bağlantısı" class="regular-text" style="width:100%;max-width:720px;"/>').val(r.download_url || '');
				$row.append($inp);
				$row.append(' ');
				$row.append($('<button type="button" class="button" data-action="copy-input"/>').text('Kopyala'));
				$res.append($row);
				$res.append($('<p class="description"/>').text('Geçici bağlantı yedeğin tamamına erişim sağlar. Yalnızca güvendiğiniz hedef sitede kullanın. Süresi dolarsa Yedekle sekmesinden yenisini alın.'));
				refreshLists();
			});
	});

	// ---------------------------------------------------------------------
	// Clone: pull from URL onto this site
	// ---------------------------------------------------------------------

	$(document).on('click', '#wpcb-clone-pull', function () {
		var url = $.trim($('#wpcb-clone-url').val());
		if (!/^https:\/\//i.test(url)) { window.alert('Kaynak sitenin doğrudan HTTPS bağlantısını girin.'); return; }
		if (!window.confirm(I.confirmRestore)) { return; }
		$('#wpcb-clone-result').hide().empty();
		$('#wpcb-clone-url').val('');
		startJob('wpcb_clone_pull',
			{
				url: url,
				restore_database: $('#wpcb-clone-db').is(':checked') ? '1' : '0',
				restore_files: $('#wpcb-clone-files').is(':checked') ? '1' : '0',
				keep_admin: $('#wpcb-clone-keep-admin').is(':checked') ? '1' : '0'
			},
			'wpcb_restore_step',
			'#wpcb-clone-progress',
			restoreDone('#wpcb-clone-result'));
	});

	// ---------------------------------------------------------------------
	// Restore: from local backup (list) / upload
	// ---------------------------------------------------------------------

	$(document).on('click', '#wpcb-restore-list button[data-action="restore"]', function () {
		var file = $(this).data('file');
		if (!window.confirm(I.confirmRestore)) { return; }
		$('#wpcb-restore-result').hide().empty();
		startJob('wpcb_restore_start',
			{
				file: file,
				restore_database: $('#wpcb-restore-db').is(':checked') ? '1' : '0',
				restore_files: $('#wpcb-restore-files').is(':checked') ? '1' : '0',
				keep_admin: $('#wpcb-restore-keep-admin').is(':checked') ? '1' : '0'
			},
			'wpcb_restore_step',
			'#wpcb-restore-progress',
			restoreDone('#wpcb-restore-result'));
	});

	$(document).on('submit', '#wpcb-upload-form', function (e) {
		e.preventDefault();
		var fileInput = $('#wpcb-upload-file')[0];
		if (!fileInput || !fileInput.files.length) { window.alert('Bir .zip dosyası seçin.'); return; }
		if (!window.confirm(I.confirmRestore)) { return; }

		var fd = new FormData();
		fd.append('action', 'wpcb_restore_upload');
		fd.append('nonce', D.nonce);
		fd.append('backup', fileInput.files[0]);
		fd.append('restore_database', $('#wpcb-restore-db').is(':checked') ? '1' : '0');
		fd.append('restore_files', $('#wpcb-restore-files').is(':checked') ? '1' : '0');
		fd.append('keep_admin', $('#wpcb-restore-keep-admin').is(':checked') ? '1' : '0');

		$('#wpcb-restore-result').hide().empty();
		showPanel('#wpcb-restore-progress');
		setMsg('#wpcb-restore-progress', 'Dosya yükleniyor...');

		$.ajax({
			url: D.ajaxUrl, method: 'POST', data: fd,
			processData: false, contentType: false, timeout: 0
		}).done(function (res) {
			if (!res || !res.success) {
				fail('#wpcb-restore-progress', res && res.data ? res.data.message : null);
				return;
			}
			handleState(res.data, 'wpcb_restore_step', '#wpcb-restore-progress', restoreDone('#wpcb-restore-result'));
		}).fail(ajaxFail('#wpcb-restore-progress'));
	});

	function restoreDone(resultSel) {
		return function (state) {
			var r = state.result || {};
			var $res = $(resultSel);
			$res.empty().show();
			$res.append($('<p/>').html('<strong>✅ Geri yükleme tamamlandı.</strong>'));
			if (r.url_changed) {
				$res.append($('<p/>').text('URL\'ler bu sitenin adresine güncellendi.'));
			}
			if (r.admin_preserved) {
				$res.append($('<p/>').text('Yönetici girişi korundu. Bu sitenin mevcut hesabıyla giriş yapın.'));
			} else {
				$res.append($('<p/>').html('Eğer kullanıcı/şifre bilgileri değiştiyse, kaynak sitenin yönetici bilgileriyle yeniden giriş yapmanız gerekebilir.'));
			}
			$res.append($('<p/>').html('Yeni adres: ').append($('<a/>').attr('href', r.home_url || D.homeUrl).text(r.home_url || D.homeUrl)));
			if (r.errors && r.errors.length) {
				$res.append($('<p/>').html('<strong>Bazı uyarılar oluştu:</strong>'));
				$res.append($('<pre class="wpcb-log"/>').text(r.errors.join('\n')));
			}
		};
	}

	// ---------------------------------------------------------------------
	// List actions: download / migrate-link / delete / copy
	// ---------------------------------------------------------------------

	$(document).on('click', '#wpcb-backup-list button[data-action="download"]', function () {
		var file = $(this).data('file');
		post('wpcb_download_link', { file: file, ttl: 3600 }).done(function (res) {
			if (res && res.success) { window.location.href = res.data.url; }
		});
	});

	$(document).on('click', '#wpcb-backup-list button[data-action="migrate-link"]', function () {
		var file = $(this).data('file');
		post('wpcb_download_link', { file: file, ttl: 259200 }).done(function (res) {
			if (!res || !res.success) { return; }
			var $res = $('#wpcb-backup-result');
			$res.empty().show();
			$res.append($('<p/>').html('<strong>Geçici taşıma bağlantısını gizli tutun.</strong> HEDEF sitede "Klonla / Taşı" sekmesine yapıştırın.'));
			var $row = $('<p class="wpcb-link-row"/>');
			$row.append($('<input type="text" readonly autocomplete="off" spellcheck="false" aria-label="Geçici taşıma bağlantısı" class="regular-text" style="width:100%;max-width:720px;"/>').val(res.data.url));
			$row.append(' ');
			$row.append($('<button type="button" class="button" data-action="copy-input"/>').text('Kopyala'));
			$res.append($row);
		});
	});

	$(document).on('click', '#wpcb-backup-list button[data-action="delete"]', function () {
		var file = $(this).data('file');
		if (!window.confirm(I.confirmDelete)) { return; }
		post('wpcb_delete_backup', { file: file }).done(function (res) {
			if (res && res.success) {
				renderList('#wpcb-backup-list', res.data.backups, 'backup');
				renderList('#wpcb-restore-list', res.data.backups, 'restore');
			} else {
				window.alert(res && res.data ? res.data.message : 'Silinemedi.');
			}
		});
	});

	$(document).on('click', 'button[data-action="copy-input"]', function () {
		var $btn = $(this);
		var $inp = $btn.closest('.wpcb-link-row').find('input');
		var val = $inp.val();
		var done = function () { $btn.text(I.copied || 'Kopyalandı!'); setTimeout(function () { $btn.text('Kopyala'); }, 1500); };
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(val).then(done, function () { $inp.select(); });
		} else {
			$inp.select();
			try { document.execCommand('copy'); done(); } catch (e) { /* noop */ }
		}
	});

	// ---------------------------------------------------------------------
	// Resume an interrupted job
	//
	// On load (and whenever a session lapse is detected) we ask the server if a
	// non-terminal job exists. If so a banner offers to continue it — the work
	// picks up from the saved offset, so an interruption at 99% costs seconds,
	// not a fresh multi-GB transfer.
	// ---------------------------------------------------------------------

	var resumeInfo = null;

	function ensureResumeBox() {
		var $box = $('#wpcb-resume-box');
		if ($box.length) { return $box; }
		$box = $(
			'<div id="wpcb-resume-box" class="notice notice-warning" style="display:none;">' +
			'<p><strong>Yarım kalan bir işlem var.</strong> <span class="wpcb-resume-msg"></span></p>' +
			'<div class="wpcb-progress" id="wpcb-resume-progress">' +
			'<div class="wpcb-bar-outer"><div class="wpcb-bar-inner" style="width:0;"></div></div>' +
			'<p class="wpcb-progress-msg"></p>' +
			'<details class="wpcb-log-wrap"><summary>Ayrıntılı günlük</summary><pre class="wpcb-log"></pre></details>' +
			'</div>' +
			'<p><button type="button" class="button button-primary" id="wpcb-resume-go">Devam Et</button> ' +
			'<button type="button" class="button button-link-delete" id="wpcb-resume-cancel">İptal Et</button> ' +
			'<button type="button" class="button" id="wpcb-resume-hide">Gizle</button></p>' +
			'</div>'
		);
		var $wrap = $('.wpcb-wrap');
		var $h1 = $wrap.find('h1').first();
		if ($h1.length) { $h1.after($box); } else { $wrap.prepend($box); }
		return $box;
	}

	function checkActiveJob(forceShow) {
		// Capability-only endpoint — works even if the page nonce has expired.
		$.ajax({ url: D.ajaxUrl, method: 'POST', data: { action: 'wpcb_active_job', nonce: D.nonce }, timeout: 30000 })
			.done(function (res) {
				if (!res || !res.success || !res.data || res.data.none) {
					if (!forceShow) { $('#wpcb-resume-box').hide(); }
					return;
				}
				renderResumeBanner(res.data);
			});
	}

	function renderResumeBanner(data) {
		var $box = ensureResumeBox();
		var st = data.state || {};
		resumeInfo = { kind: data.kind, step: data.step, id: st.id };
		var kindLabel = data.kind === 'backup' ? 'Yedekleme' : 'Geri yükleme / klonlama';
		$box.removeClass('wpcb-has-error');
		$box.find('.wpcb-resume-msg').text(kindLabel + ' — ' + (st.message || '') + ' (%' + (st.percent || 0) + ')');
		setBar('#wpcb-resume-progress', st.percent || 0);
		setMsg('#wpcb-resume-progress', st.message || '');
		setLog('#wpcb-resume-progress', st.log);
		$box.show();
	}

	function resumeActiveJob() {
		if (!resumeInfo) { checkActiveJob(true); return; }
		$('#wpcb-resume-box').removeClass('wpcb-has-error');
		setMsg('#wpcb-resume-progress', 'Devam ediliyor...');
		refreshNonce(function () {
			// Re-fetch the freshest snapshot, then let the normal step loop drive
			// it to completion (with full auth/transient recovery).
			$.ajax({ url: D.ajaxUrl, method: 'POST', data: { action: 'wpcb_active_job', nonce: D.nonce }, timeout: 30000 })
				.done(function (res) {
					if (!res || !res.success || !res.data || res.data.none) {
						onResumeDone(resumeInfo ? resumeInfo.kind : '', { phase: 'done', percent: 100, result: {} });
						return;
					}
					handleState(res.data.state, res.data.step, '#wpcb-resume-progress', function (state) {
						onResumeDone(res.data.kind, state);
					});
				})
				.fail(function () {
					fail('#wpcb-resume-progress', 'Devam edilemedi. Lütfen sayfayı yenileyip tekrar deneyin.');
				});
		}, function () {
			fail('#wpcb-resume-progress', 'Hâlâ giriş yapılmamış görünüyor. Lütfen YENİ bir sekmede WordPress yönetimine giriş yapın, sonra tekrar "Devam Et"e basın.');
		});
	}

	function onResumeDone(kind, state) {
		var $box = $('#wpcb-resume-box');
		if (state && state.phase === 'error') {
			$box.addClass('wpcb-has-error');
			$box.find('.wpcb-resume-msg').text('Hata: ' + (state.error || state.message || ''));
			return;
		}
		setBar('#wpcb-resume-progress', 100);
		$box.find('.wpcb-resume-msg').text('✅ İşlem tamamlandı.');
		resumeInfo = null;
		refreshLists();
		if (kind === 'restore') {
			var r = (state && state.result) || {};
			setMsg('#wpcb-resume-progress', 'Geri yükleme tamamlandı. Yeni adres: ' + (r.home_url || D.homeUrl || ''));
		}
	}

	function cancelBackup(id, onDone) {
		if (!id || !window.confirm(I.confirmCancel || 'Devam eden yedekleme iptal edilsin mi?')) { return; }
		post('wpcb_backup_cancel', { id: id })
			.done(function (res) {
				if (res && res.success) { if (onDone) { onDone(res.data); } return; }
				window.alert(res && res.data && res.data.message ? res.data.message : 'Yedekleme iptal edilemedi.');
			})
			.fail(ajaxFail('#wpcb-resume-progress'));
	}

	$(document).on('click', '#wpcb-resume-cancel', function () {
		if (!resumeInfo) { return; }
		var id = resumeInfo.id;
		cancelBackup(id, function () {
			$('#wpcb-resume-box').hide();
			resumeInfo = null;
			refreshLists();
		});
	});

	$(document).on('click', '#wpcb-resume-go', resumeActiveJob);
	$(document).on('click', '#wpcb-resume-hide', function () { $('#wpcb-resume-box').hide(); });

	// ---------------------------------------------------------------------
	// Init
	// ---------------------------------------------------------------------

	$(function () {
		refreshLists();
		loadLog();
		checkActiveJob(false);
	});

})(jQuery);
