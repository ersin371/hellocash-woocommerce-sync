(function ($) {
	'use strict';

	function post(action, data) {
		data = data || {};
		data.action = action;
		data.nonce = helloCashWooSync.nonce;
		return $.post(helloCashWooSync.ajaxUrl, data);
	}

	$('#hellocash-check-updates').on('click', function () {
		var $status = $('#hellocash-update-status');
		$status.text(helloCashWooSync.i18n.checking || helloCashWooSync.i18n.saving);
		post('hellocash_woo_sync_check_updates').done(function (response) {
			if (response && response.success) {
				$status.text(response.data.message || '');
			} else {
				$status.text((response && response.data && response.data.message) || helloCashWooSync.i18n.error);
			}
		}).fail(function (xhr) {
			var message = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
			$status.text(message || helloCashWooSync.i18n.error);
		});
	});

	$('#hellocash-test-connection').on('click', function () {
		var $status = $('#hellocash-connection-status');
		$status.text(helloCashWooSync.i18n.testing);
		post('hellocash_woo_sync_test_connection').done(function (response) {
			if (response && response.success) {
				$status.text(response.data.name + ' – ' + response.data.status);
				window.location.reload();
			} else {
				$status.text((response && response.data && response.data.message) || helloCashWooSync.i18n.error);
			}
		}).fail(function (xhr) {
			var message = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
			$status.text(message || helloCashWooSync.i18n.error);
		});
	});

	$('.hellocash-refresh-lists').on('click', function () {
		var $button = $(this);
		$button.prop('disabled', true);
		post('hellocash_woo_sync_refresh_lists').done(function (response) {
			if (response && response.success) {
				window.location.reload();
			} else {
				$button.prop('disabled', false);
				alert((response && response.data && response.data.message) || helloCashWooSync.i18n.error);
			}
		}).fail(function () {
			$button.prop('disabled', false);
			alert(helloCashWooSync.i18n.error);
		});
	});

	$('#hellocash-add-payment-map').on('click', function () {
		var template = document.getElementById('hellocash-payment-map-template');
		if (!template) {
			return;
		}
		$('#hellocash-custom-payment-maps').append(template.innerHTML);
	});

	$('.hellocash-sync-now').on('click', function () {
		var mode = $(this).data('mode');
		var $status = $('.hellocash-sync-status-' + mode);
		$status.text(helloCashWooSync.i18n.saving);
		post(mode === 'price' ? 'hellocash_woo_sync_price_now' : 'hellocash_woo_sync_stock_now').done(function (response) {
			if (response && response.success) {
				$status.text('OK: ' + response.data.updated + ' / ' + response.data.skipped + ' / ' + response.data.failed);
			} else {
				$status.text(helloCashWooSync.i18n.error);
			}
		}).fail(function () {
			$status.text(helloCashWooSync.i18n.error);
		});
	});

	$(document).on('click', '.hellocash-order-action', function () {
		var $box = $(this).closest('.hellocash-metabox');
		var $status = $box.find('.hellocash-metabox-status');
		$status.text(helloCashWooSync.i18n.saving);
		post('hellocash_woo_sync_order_action', {
			order_id: $box.data('order-id'),
			order_action: $(this).data('action')
		}).done(function (response) {
			if (response && response.success) {
				window.location.reload();
			} else {
				$status.text((response && response.data && response.data.message) || helloCashWooSync.i18n.error);
			}
		}).fail(function (xhr) {
			var message = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
			$status.text(message || helloCashWooSync.i18n.error);
		});
	});

	var searchTimer = null;
	$(document).on('input', '.hellocash-article-search', function () {
		var $input = $(this);
		var term = $input.val();
		clearTimeout(searchTimer);
		searchTimer = setTimeout(function () {
			$.get(helloCashWooSync.ajaxUrl, {
				action: 'hellocash_woo_sync_search_articles',
				nonce: helloCashWooSync.nonce,
				term: term
			}).done(function (response) {
				var $results = $input.siblings('.hellocash-article-results');
				if (!$results.length) {
					$results = $input.closest('td, p, div').find('.hellocash-article-results');
				}
				$results.empty();
				if (!response || !response.success) {
					return;
				}
				response.data.forEach(function (article) {
					var label = article.name + (article.code ? ' [' + article.code + ']' : '') + ' #' + article.id;
					$('<button type="button" class="button-link"/>')
						.text(label)
						.attr('data-id', article.id)
						.appendTo($results);
				});
			});
		}, 250);
	});

	$(document).on('click', '.hellocash-article-results button', function () {
		var id = $(this).data('id');
		var $wrap = $(this).closest('td, p, div');
		var $hidden = $wrap.find('input[type="hidden"]').first();
		if ($wrap.is('tr') || $wrap.closest('tr').length) {
			$wrap.closest('tr').find('.hellocash-link-id').val(id);
		} else if ($hidden.length) {
			$hidden.val(id);
		}
		$wrap.find('.hellocash-article-current').text('#' + id);
		$wrap.find('.hellocash-article-results').empty();
	});

	$(document).on('click', '.hellocash-save-link', function () {
		var $row = $(this).closest('tr');
		post('hellocash_woo_sync_save_link', {
			product_id: $row.data('product-id'),
			article_id: $row.find('.hellocash-link-id').val()
		}).done(function (response) {
			alert((response && response.data && response.data.message) || helloCashWooSync.i18n.error);
		});
	});

	function exportOptions() {
		return {
			export_categories: $('#hellocash-export-categories').is(':checked') ? 1 : 0,
			link_only: $('#hellocash-export-link-only').is(':checked') ? 1 : 0,
			include_stock: $('#hellocash-export-stock').is(':checked') ? 1 : 0
		};
	}

	function renderJob(job) {
		if (!job) {
			return;
		}
		$('.hellocash-progress-bar').css('width', (job.progress || 0) + '%');
		var counts = job.counts || {};
		$('#hellocash-export-status').text(
			(job.status || '') + ' ' + (job.index || 0) + '/' + (job.total || 0) +
			' | erstellt ' + (counts.created || counts.create || 0) +
			' | verknüpft ' + (counts.linked || counts.link || 0) +
			' | übersprungen ' + (counts.skipped || counts.skip || 0) +
			' | fehlgeschlagen ' + (counts.failed || 0)
		);
		if (job.log) {
			$('#hellocash-export-log').text(JSON.stringify(job.log, null, 2));
		} else if (job.samples) {
			$('#hellocash-export-log').text(JSON.stringify(job, null, 2));
		}
	}

	var exportRunning = false;

	function runBatches() {
		if (!exportRunning) {
			return;
		}
		post('hellocash_woo_sync_export_batch').done(function (response) {
			if (!response || !response.success) {
				exportRunning = false;
				$('#hellocash-export-status').text(helloCashWooSync.i18n.error);
				return;
			}
			renderJob(response.data);
			if (response.data.status === 'running') {
				runBatches();
			} else {
				exportRunning = false;
			}
		}).fail(function () {
			exportRunning = false;
			$('#hellocash-export-status').text(helloCashWooSync.i18n.error);
		});
	}

	$('#hellocash-export-preview').on('click', function () {
		post('hellocash_woo_sync_export_preview', exportOptions()).done(function (response) {
			if (response && response.success) {
				renderJob(response.data);
			} else {
				$('#hellocash-export-status').text((response && response.data && response.data.message) || helloCashWooSync.i18n.error);
			}
		});
	});

	$('#hellocash-export-start').on('click', function () {
		post('hellocash_woo_sync_export_start', exportOptions()).done(function (response) {
			if (response && response.success) {
				renderJob(response.data);
				exportRunning = true;
				runBatches();
			}
		});
	});

	$('#hellocash-export-pause').on('click', function () {
		exportRunning = false;
		post('hellocash_woo_sync_export_control', { status: 'paused' }).done(function (response) {
			if (response && response.success) {
				renderJob(response.data);
			}
		});
	});

	$('#hellocash-export-resume').on('click', function () {
		post('hellocash_woo_sync_export_control', { status: 'running' }).done(function (response) {
			if (response && response.success) {
				renderJob(response.data);
				exportRunning = true;
				runBatches();
			}
		});
	});

	$('#hellocash-export-stop').on('click', function () {
		exportRunning = false;
		post('hellocash_woo_sync_export_control', { status: 'stopped' }).done(function (response) {
			if (response && response.success) {
				renderJob(response.data);
			}
		});
	});

	function renderImport(job) {
		if (!job) {
			return;
		}
		$('#hellocash-import-progress-bar').css('width', (job.progress || 0) + '%');
		var counts = job.counts || {};
		var summary = (job.status || '') + ' ' + (job.index || 0) + '/' + (job.total || 0);
		if (typeof job.linked !== 'undefined' && !job.counts) {
			summary = 'bereits verknüpft ' + (job.linked || 0) +
				' | per SKU verknüpfbar ' + (job.linkable || 0) +
				' | neue Entwürfe ' + (job.create || 0) +
				' | übersprungen ' + (job.skip || 0);
		} else {
			summary += ' | angelegt ' + (counts.created || 0) +
				' | verknüpft ' + (counts.linked || 0) +
				' | übersprungen ' + (counts.skipped || 0) +
				' | fehlgeschlagen ' + (counts.failed || 0);
		}
		$('#hellocash-import-status').text(summary);
		if (job.samples) {
			$('#hellocash-import-log').text(JSON.stringify(job.samples, null, 2));
		} else if (job.log) {
			$('#hellocash-import-log').text(JSON.stringify(job.log, null, 2));
		}
		var $created = $('#hellocash-import-created');
		$created.empty();
		(job.created || []).forEach(function (item) {
			var $li = $('<li/>');
			if (item.edit_url) {
				$('<a/>').attr('href', item.edit_url).text(item.name || ('#' + item.product_id)).appendTo($li);
			} else {
				$li.text(item.name || ('#' + item.product_id));
			}
			$created.append($li);
		});
	}

	var importRunning = false;

	function runImportBatches() {
		if (!importRunning) {
			return;
		}
		post('hellocash_woo_sync_import_batch').done(function (response) {
			if (!response || !response.success) {
				importRunning = false;
				$('#hellocash-import-status').text(helloCashWooSync.i18n.error);
				return;
			}
			renderImport(response.data);
			if (response.data.status === 'running') {
				runImportBatches();
			} else {
				importRunning = false;
			}
		}).fail(function () {
			importRunning = false;
			$('#hellocash-import-status').text(helloCashWooSync.i18n.error);
		});
	}

	$('#hellocash-import-preview').on('click', function () {
		post('hellocash_woo_sync_import_preview').done(function (response) {
			if (response && response.success) {
				renderImport(response.data);
			} else {
				$('#hellocash-import-status').text((response && response.data && response.data.message) || helloCashWooSync.i18n.error);
			}
		});
	});

	$('#hellocash-import-start').on('click', function () {
		post('hellocash_woo_sync_import_start').done(function (response) {
			if (response && response.success) {
				renderImport(response.data);
				importRunning = true;
				runImportBatches();
			}
		});
	});

	$('#hellocash-import-pause').on('click', function () {
		importRunning = false;
		post('hellocash_woo_sync_import_control', { status: 'paused' }).done(function (response) {
			if (response && response.success) {
				renderImport(response.data);
			}
		});
	});

	$('#hellocash-import-resume').on('click', function () {
		post('hellocash_woo_sync_import_control', { status: 'running' }).done(function (response) {
			if (response && response.success) {
				renderImport(response.data);
				importRunning = true;
				runImportBatches();
			}
		});
	});

	$('#hellocash-import-stop').on('click', function () {
		importRunning = false;
		post('hellocash_woo_sync_import_control', { status: 'stopped' }).done(function (response) {
			if (response && response.success) {
				renderImport(response.data);
			}
		});
	});
})(jQuery);
