/* MG True Backup — admin dashboard */
( function () {
	'use strict';

	var cfg = window.ASBS || {};
	var t = cfg.i18n || {};
	var running = false;

	function $( sel, root ) { return ( root || document ).querySelector( sel ); }
	function $$( sel, root ) { return Array.prototype.slice.call( ( root || document ).querySelectorAll( sel ) ); }

	function escapeHtml( str ) {
		var div = document.createElement( 'div' );
		div.textContent = str == null ? '' : String( str );
		return div.innerHTML;
	}

	/* ---------- AJAX ---------- */

	function post( action, data, withNonce ) {
		var body = data instanceof FormData ? data : new FormData();
		if ( ! ( data instanceof FormData ) && data ) {
			Object.keys( data ).forEach( function ( key ) {
				var value = data[ key ];
				if ( Array.isArray( value ) ) {
					value.forEach( function ( v ) { body.append( key + '[]', v ); } );
				} else {
					body.append( key, value );
				}
			} );
		}
		body.append( 'action', 'asbs_' + action );
		if ( withNonce !== false ) {
			body.append( 'nonce', cfg.nonce );
		}
		return fetch( cfg.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( res ) {
				return res.text().then( function ( text ) {
					var json;
					try {
						json = JSON.parse( text );
					} catch ( e ) {
						var err = new Error( 'The server returned an unexpected response (HTTP ' + res.status + ').' );
						err.retryable = true;
						throw err;
					}
					if ( ! json.success ) {
						throw new Error( ( json.data && json.data.message ) || 'Request failed.' );
					}
					return json.data;
				} );
			} );
	}

	/* ---------- Toasts ---------- */

	function toast( message, type ) {
		var box = $( '.asb-toasts' );
		if ( ! box ) { return; }
		var el = document.createElement( 'div' );
		el.className = 'asb-toast is-' + ( type || 'success' );
		el.innerHTML = '<span class="dashicons dashicons-' + ( type === 'error' ? 'warning' : 'yes-alt' ) + '"></span><span>' + escapeHtml( message ) + '</span>';
		box.appendChild( el );
		setTimeout( function () { el.remove(); }, 5000 );
	}

	/* ---------- Confirm dialog ---------- */

	function confirmDialog( message, yesLabel ) {
		var modal = $( '#asb-confirm' );
		$( '.asb-modal-message', modal ).textContent = message;
		var yes = $( '[data-answer="yes"]', modal );
		var defaultLabel = yes.getAttribute( 'data-default' ) || yes.textContent;
		yes.setAttribute( 'data-default', defaultLabel );
		yes.textContent = yesLabel || defaultLabel;
		modal.hidden = false;
		yes.focus();

		return new Promise( function ( resolve ) {
			function done( answer ) {
				modal.hidden = true;
				modal.removeEventListener( 'click', onClick );
				document.removeEventListener( 'keydown', onKey );
				resolve( answer );
			}
			function onClick( e ) {
				var btn = e.target.closest( '[data-answer]' );
				if ( btn ) { done( btn.getAttribute( 'data-answer' ) === 'yes' ); }
				else if ( e.target === modal ) { done( false ); }
			}
			function onKey( e ) { if ( e.key === 'Escape' ) { done( false ); } }
			modal.addEventListener( 'click', onClick );
			document.addEventListener( 'keydown', onKey );
		} );
	}

	/* ---------- Progress modal + job runner ---------- */

	var modal = {
		el: function () { return $( '#asb-progress' ); },
		open: function ( title ) {
			var el = this.el();
			el.className = 'asb-modal';
			$( '.asb-progress-icon .dashicons', el ).className = 'dashicons dashicons-update';
			$( '.asb-modal-title', el ).textContent = title;
			$( '.asb-modal-message', el ).textContent = '';
			$( '.asb-log', el ).innerHTML = '';
			this.setProgress( 0 );
			this.actions( [ { label: 'Cancel', cls: 'asb-btn-ghost', id: 'cancel' } ] );
			el.hidden = false;
		},
		setProgress: function ( pct ) {
			var el = this.el();
			$( '.asb-progress-bar', el ).style.width = pct + '%';
			$( '.asb-progress-percent', el ).textContent = pct + '%';
		},
		update: function ( job ) {
			var el = this.el();
			this.setProgress( job.progress || 0 );
			$( '.asb-modal-message', el ).textContent = job.message || '';
			var log = $( '.asb-log', el );
			log.innerHTML = ( job.log || [] ).map( function ( row ) {
				return '<li>' + escapeHtml( row[ 1 ] ) + '</li>';
			} ).join( '' );
			log.scrollTop = log.scrollHeight;
		},
		finish: function ( ok, title, message, buttons ) {
			var el = this.el();
			el.classList.add( ok ? 'is-done' : 'is-error' );
			$( '.asb-progress-icon .dashicons', el ).className = 'dashicons dashicons-' + ( ok ? 'yes-alt' : 'warning' );
			$( '.asb-modal-title', el ).textContent = title;
			$( '.asb-modal-message', el ).textContent = message;
			if ( ok ) { this.setProgress( 100 ); }
			this.actions( buttons );
		},
		actions: function ( buttons ) {
			var box = $( '.asb-modal-actions', this.el() );
			box.innerHTML = '';
			( buttons || [] ).forEach( function ( b ) {
				var node = document.createElement( b.href ? 'a' : 'button' );
				node.className = 'asb-btn ' + ( b.cls || 'asb-btn-primary' );
				node.textContent = b.label;
				if ( b.href ) {
					node.href = b.href;
					if ( b.newTab ) { node.target = '_blank'; node.rel = 'noopener'; }
				} else {
					node.type = 'button';
				}
				if ( b.id ) { node.setAttribute( 'data-action', b.id ); }
				if ( b.onClick ) { node.addEventListener( 'click', b.onClick ); }
				box.appendChild( node );
			} );
		}
	};

	function reloadButton( label ) {
		return { label: label || 'Close', cls: 'asb-btn-outline', onClick: function () { window.location.reload(); } };
	}

	function successButtons( job ) {
		var r = job.result || {};
		switch ( job.type ) {
			case 'backup':
				return r.download ? [ { label: 'Download backup', href: r.download, cls: 'asb-btn-success' }, reloadButton() ] : [ reloadButton() ];
			case 'staging_push':
				return [ { label: 'View live site', href: r.url, newTab: true, cls: 'asb-btn-success' }, reloadButton() ];
			case 'fetch':
				return [ { label: 'Restore it now', href: restoreUrl( r.file ), cls: 'asb-btn-success' }, reloadButton() ];
			case 'staging':
				return [
					{ label: 'Open staging site', href: r.url, newTab: true, cls: 'asb-btn-success' },
					{ label: 'Staging WP Admin', href: r.admin, newTab: true, cls: 'asb-btn-outline' },
					reloadButton()
				];
			case 'restore':
				return [ { label: 'Log in again', href: r.login, cls: 'asb-btn-success' } ];
		}
		return [ reloadButton() ];
	}

	function runJob( job, secret, type ) {
		running = true;
		modal.open( t[ type ] || 'Working…' );
		var failures = 0;
		var stopped = false;

		var cancelBtn = $( '[data-action="cancel"]', modal.el() );
		if ( cancelBtn ) {
			cancelBtn.addEventListener( 'click', function () {
				cancelBtn.disabled = true;
				cancelBtn.textContent = 'Cancelling…';
				post( 'cancel', { job: job } ).catch( function () {} );
			} );
		}

		function tick() {
			if ( stopped ) { return; }
			post( 'run', { job: job, secret: secret }, false )
				.then( function ( res ) {
					failures = 0;
					modal.update( res );
					if ( res.status === 'running' ) {
						setTimeout( tick, 400 );
						return;
					}
					stopped = true;
					running = false;
					if ( res.status === 'done' ) {
						modal.finish( true, 'All done!', res.message, successButtons( res ) );
					} else if ( res.status === 'cancelled' ) {
						modal.finish( false, 'Cancelled', res.message, [ reloadButton() ] );
					} else {
						modal.finish( false, 'Something went wrong', res.message, [ reloadButton() ] );
					}
				} )
				.catch( function ( err ) {
					failures++;
					// Timeouts and gateway errors are usually temporary: the server keeps working.
					if ( failures <= 15 ) {
						$( '.asb-modal-message', modal.el() ).textContent = 'Server is busy, retrying… (' + failures + ')';
						setTimeout( tick, Math.min( 2000 * failures, 10000 ) );
						return;
					}
					stopped = true;
					running = false;
					modal.finish( false, 'Connection lost', err.message, [ reloadButton( 'Reload page' ) ] );
				} );
		}
		tick();
	}

	function startJob( action, data, type, button ) {
		if ( button ) { button.disabled = true; }
		return post( action, data )
			.then( function ( res ) { runJob( res.job, res.secret, type ); } )
			.catch( function ( err ) { toast( err.message, 'error' ); } )
			.then( function () { if ( button ) { button.disabled = false; } } );
	}

	window.addEventListener( 'beforeunload', function ( e ) {
		if ( running ) {
			e.preventDefault();
			e.returnValue = t.leaveWarning;
			return t.leaveWarning;
		}
	} );

	/* ---------- Backups ---------- */

	function initBackupForm() {
		var form = $( '#asb-backup-form' );
		if ( ! form ) { return; }

		$$( '.asb-preset', form ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var wanted = btn.getAttribute( 'data-preset' ).split( ',' );
				$$( '.asb-preset', form ).forEach( function ( b ) { b.classList.toggle( 'is-active', b === btn ); } );
				$$( 'input[name="components[]"]', form ).forEach( function ( input ) {
					input.checked = wanted.indexOf( input.value ) !== -1;
				} );
			} );
		} );

		$$( 'input[name="components[]"]', form ).forEach( function ( input ) {
			input.addEventListener( 'change', function () {
				$$( '.asb-preset', form ).forEach( function ( b ) { b.classList.remove( 'is-active' ); } );
			} );
		} );

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			var components = $$( 'input[name="components[]"]:checked', form ).map( function ( i ) { return i.value; } );
			var options = $$( 'input[name="options[]"]:checked', form ).map( function ( i ) { return i.value; } );
			startJob( 'start_backup', {
				components: components,
				options: options,
				note: form.elements.note.value,
				password: form.elements.password ? form.elements.password.value : '',
				remote: form.elements.remote && form.elements.remote.checked ? '1' : '0'
			}, 'backup', $( 'button[type="submit"]', form ) );
		} );

		if ( /[?&]start=1/.test( window.location.search ) ) {
			$( '#asb-create' ).scrollIntoView( { behavior: 'smooth' } );
			$( '#asb-create' ).classList.add( 'is-highlight' );
		}
	}

	function restoreUrl( file ) {
		return window.location.pathname + '?page=asbs&tab=backups&restore=' + encodeURIComponent( file );
	}

	/**
	 * Restore dialog: pick components (only those in the backup) and give the password if encrypted.
	 */
	function restore( file ) {
		var row = $( 'tr[data-file="' + file.replace( /"/g, '' ) + '"]' );
		var parts = row ? ( row.getAttribute( 'data-components' ) || '' ).split( ',' ) : [];
		var encrypted = row && row.getAttribute( 'data-encrypted' ) === '1';
		var dialog = $( '#asb-restore' );
		var form = $( 'form', dialog );

		$$( '[data-part]', dialog ).forEach( function ( label ) {
			var has = ! parts[ 0 ] || parts.indexOf( label.getAttribute( 'data-part' ) ) !== -1;
			label.hidden = ! has;
			$( 'input', label ).checked = has;
		} );
		$( '.asb-restore-password', dialog ).hidden = ! encrypted;
		form.elements.password.value = '';
		dialog.hidden = false;

		function close() {
			dialog.hidden = true;
			form.removeEventListener( 'submit', onSubmit );
			dialog.removeEventListener( 'click', onClick );
		}
		function onClick( e ) {
			if ( e.target === dialog || e.target.closest( '[data-answer="no"]' ) ) { close(); }
		}
		function onSubmit( e ) {
			e.preventDefault();
			var components = $$( '[data-part]:not([hidden]) input:checked', dialog ).map( function ( i ) { return i.value; } );
			if ( ! components.length ) {
				toast( 'Select at least one part to restore.', 'error' );
				return;
			}
			if ( encrypted && ! form.elements.password.value ) {
				toast( 'Please enter the backup password.', 'error' );
				return;
			}
			var password = form.elements.password.value;
			close();
			startJob( 'start_restore', { file: file, components: components, password: password }, 'restore' );
		}
		form.addEventListener( 'submit', onSubmit );
		dialog.addEventListener( 'click', onClick );
	}

	function showLog( id ) {
		var dialog = $( '#asb-logview' );
		var pre = $( '.asb-logtext', dialog );
		pre.textContent = 'Loading…';
		dialog.hidden = false;
		post( 'get_log', { id: id } ).then( function ( res ) {
			pre.textContent = res.log || '(empty)';
			pre.scrollTop = pre.scrollHeight;
		} ).catch( function ( err ) { pre.textContent = err.message; } );
	}

	function initDialogs() {
		var logview = $( '#asb-logview' );
		if ( logview ) {
			logview.addEventListener( 'click', function ( e ) {
				if ( e.target === logview || e.target.closest( '[data-answer="no"]' ) ) { logview.hidden = true; }
				if ( e.target.closest( '[data-asb-copy-log]' ) && navigator.clipboard ) {
					navigator.clipboard.writeText( $( '.asb-logtext', logview ).textContent ).then( function () { toast( 'Log copied.' ); } );
				}
			} );
		}
		document.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Escape' ) {
				$$( '#asb-logview, #asb-restore' ).forEach( function ( d ) { d.hidden = true; } );
				closeMenus();
			}
		} );
	}

	function closeMenus( except ) {
		$$( '.asb-menu-list' ).forEach( function ( list ) {
			if ( list !== except ) { list.hidden = true; }
		} );
	}

	function initBackupTable() {
		document.addEventListener( 'click', function ( e ) {
			var menuBtn = e.target.closest( '[data-asb-menu]' );
			if ( menuBtn ) {
				var list = menuBtn.nextElementSibling;
				closeMenus( list );
				list.hidden = ! list.hidden;
				return;
			}
			if ( ! e.target.closest( '.asb-menu-list' ) ) {
				closeMenus();
			}

			var restoreBtn = e.target.closest( '[data-asb-restore]' );
			if ( restoreBtn ) {
				restore( restoreBtn.getAttribute( 'data-asb-restore' ) );
				return;
			}
			var logBtn = e.target.closest( '[data-asb-log]' );
			if ( logBtn ) {
				closeMenus();
				showLog( logBtn.getAttribute( 'data-asb-log' ) );
				return;
			}
			var lockBtn = e.target.closest( '[data-asb-lock]' );
			if ( lockBtn ) {
				post( 'toggle_lock', { file: lockBtn.getAttribute( 'data-asb-lock' ) } ).then( function ( res ) {
					toast( res.locked ? 'Backup locked — it will never be deleted automatically.' : 'Backup unlocked.' );
					setTimeout( function () { window.location.reload(); }, 600 );
				} ).catch( function ( err ) { toast( err.message, 'error' ); } );
				return;
			}
			var uploadBtn = e.target.closest( '[data-asb-upload]' );
			if ( uploadBtn ) {
				closeMenus();
				startJob( 'start_upload', { file: uploadBtn.getAttribute( 'data-asb-upload' ) }, 'upload' );
				return;
			}
			var fetchBtn = e.target.closest( '[data-asb-fetch]' );
			if ( fetchBtn ) {
				startJob( 'start_fetch', { file: fetchBtn.getAttribute( 'data-asb-fetch' ), storage: fetchBtn.getAttribute( 'data-storage' ) }, 'fetch', fetchBtn );
				return;
			}
			var deleteBtn = e.target.closest( '[data-asb-delete]' );
			if ( deleteBtn ) {
				var file = deleteBtn.getAttribute( 'data-asb-delete' );
				confirmDialog( t.confirmDelete, 'Delete' ).then( function ( ok ) {
					if ( ! ok ) { return; }
					post( 'delete_backup', { file: file } ).then( function () {
						var row = deleteBtn.closest( 'tr' );
						row.classList.add( 'is-removing' );
						setTimeout( function () { row.remove(); }, 300 );
						toast( 'Backup deleted.' );
					} ).catch( function ( err ) { toast( err.message, 'error' ); } );
				} );
			}
		} );
	}

	/* ---------- Upload (chunked) ---------- */

	function initUpload() {
		var zone = $( '#asb-dropzone' );
		var input = $( '#asb-file' );
		if ( ! zone || ! input ) { return; }
		var busy = false;

		[ 'dragenter', 'dragover' ].forEach( function ( ev ) {
			zone.addEventListener( ev, function ( e ) { e.preventDefault(); zone.classList.add( 'is-over' ); } );
		} );
		[ 'dragleave', 'drop' ].forEach( function ( ev ) {
			zone.addEventListener( ev, function ( e ) { e.preventDefault(); zone.classList.remove( 'is-over' ); } );
		} );
		zone.addEventListener( 'drop', function ( e ) {
			if ( e.dataTransfer.files.length ) { upload( e.dataTransfer.files[ 0 ] ); }
		} );
		input.addEventListener( 'change', function () {
			if ( input.files.length ) { upload( input.files[ 0 ] ); }
			input.value = '';
		} );
		zone.addEventListener( 'click', function ( e ) {
			if ( busy ) { e.preventDefault(); }
		} );

		function upload( file ) {
			if ( busy ) { return; }
			if ( ! /\.asb$/i.test( file.name ) ) {
				toast( 'Please choose a .asb backup file created by this plugin.', 'error' );
				return;
			}
			busy = true;
			zone.classList.add( 'is-busy' );
			var progress = $( '.asb-upload-progress', zone );
			var bar = $( '.asb-progress-bar', progress );
			var text = $( '.asb-upload-text', progress );
			progress.hidden = false;

			var size = cfg.chunkSize;
			var total = Math.max( 1, Math.ceil( file.size / size ) );
			var id = Math.random().toString( 36 ).slice( 2 ) + Date.now().toString( 36 );

			function send( index, attempt ) {
				var fd = new FormData();
				fd.append( 'upload_id', id );
				fd.append( 'index', index );
				fd.append( 'total', total );
				fd.append( 'name', file.name );
				fd.append( 'chunk', file.slice( index * size, ( index + 1 ) * size ), 'chunk' );
				return post( 'upload_chunk', fd ).then( function ( res ) {
					var pct = Math.round( ( index + 1 ) / total * 100 );
					bar.style.width = pct + '%';
					text.textContent = 'Uploading ' + file.name + ' — ' + pct + '%';
					return index + 1 < total ? send( index + 1, 0 ) : res;
				}, function ( err ) {
					if ( attempt < 3 && index < total - 1 ) {
						return new Promise( function ( r ) { setTimeout( r, 1500 ); } ).then( function () { return send( index, attempt + 1 ); } );
					}
					throw err;
				} );
			}

			text.textContent = 'Uploading ' + file.name + ' — 0%';
			send( 0, 0 ).then( function ( res ) {
				text.textContent = 'Upload complete.';
				return confirmDialog( t.uploadDone, 'Choose what to restore' ).then( function ( ok ) {
					window.location.href = ok ? restoreUrl( res.file ) : window.location.href;
				} );
			} ).catch( function ( err ) {
				toast( err.message, 'error' );
				text.textContent = err.message;
			} ).then( function () {
				busy = false;
				zone.classList.remove( 'is-busy' );
			} );
		}
	}

	/* ---------- Staging ---------- */

	function slugify( value ) {
		return value.toLowerCase().normalize( 'NFKD' ).replace( /[̀-ͯ]/g, '' )
			.replace( /[^a-z0-9]+/g, '-' ).replace( /^-+|-+$/g, '' );
	}

	function initStaging() {
		var form = $( '#asb-staging-form' );
		if ( form ) {
			var preview = $( '.asb-url-preview', form );
			var update = function () {
				var slug = slugify( form.elements.name.value );
				preview.textContent = slug ? cfg.siteUrl + '/' + slug + '/' : '';
			};
			form.elements.name.addEventListener( 'input', update );
			update();

			form.addEventListener( 'submit', function ( e ) {
				e.preventDefault();
				startJob( 'start_staging', { name: form.elements.name.value, uploads: form.elements.uploads.checked ? '1' : '0' }, 'staging', $( 'button[type="submit"]', form ) );
			} );
		}

		document.addEventListener( 'click', function ( e ) {
			var pushBtn = e.target.closest( '[data-asb-push]' );
			if ( pushBtn ) {
				openPush( pushBtn );
				return;
			}
			var btn = e.target.closest( '[data-asb-delete-staging]' );
			if ( ! btn ) { return; }
			confirmDialog( t.confirmStaging, 'Delete staging site' ).then( function ( ok ) {
				if ( ok ) { startJob( 'delete_staging', { slug: btn.getAttribute( 'data-asb-delete-staging' ) }, 'staging_delete', btn ); }
			} );
		} );
	}

	/**
	 * "Push to live" dialog: choose parts and tables, then run the push job.
	 */
	function openPush( btn ) {
		var dialog = $( '#asb-push' );
		if ( ! dialog ) { return; }
		var form = $( 'form', dialog );
		var slug = btn.getAttribute( 'data-asb-push' );
		var tables = JSON.parse( btn.getAttribute( 'data-tables' ) || '{}' );
		var picker = $( '.asb-table-picker', dialog );
		var count = $( '.asb-push-count', dialog );

		$( '.asb-modal-message', dialog ).textContent = 'Apply the changes made on staging "' + btn.getAttribute( 'data-name' ) + '" to this live site. Choose what to push:';
		picker.innerHTML = Object.keys( tables ).map( function ( name ) {
			return '<label><input type="checkbox" name="tables[]" value="' + escapeHtml( name ) + '" checked> <span class="asb-table-name">' + escapeHtml( name ) + '</span><span class="asb-table-size">' + escapeHtml( tables[ name ] ) + '</span></label>';
		} ).join( '' );

		function refresh() {
			var all = $$( 'input[name="tables[]"]', picker ).length;
			var on = $$( 'input[name="tables[]"]:checked', picker ).length;
			count.textContent = '(' + on + ' of ' + all + ')';
			var db = $( 'input[value="database"]', form ).checked;
			$( '.asb-push-tables', dialog ).hidden = ! db;
		}
		refresh();
		dialog.hidden = false;

		function close() {
			dialog.hidden = true;
			form.removeEventListener( 'submit', onSubmit );
			dialog.removeEventListener( 'click', onClick );
			form.removeEventListener( 'change', refresh );
		}
		function onClick( e ) {
			if ( e.target === dialog || e.target.closest( '[data-answer="no"]' ) ) { close(); return; }
			var sel = e.target.closest( '[data-tables]' );
			if ( sel ) {
				$$( 'input[name="tables[]"]', picker ).forEach( function ( i ) { i.checked = sel.getAttribute( 'data-tables' ) === 'all'; } );
				refresh();
			}
		}
		function onSubmit( e ) {
			e.preventDefault();
			var components = $$( 'input[name="components[]"]:checked', form ).map( function ( i ) { return i.value; } );
			var chosen = $$( 'input[name="tables[]"]:checked', picker ).map( function ( i ) { return i.value; } );
			if ( ! components.length ) { toast( 'Choose at least one thing to push.', 'error' ); return; }
			if ( components.indexOf( 'database' ) !== -1 && ! chosen.length ) { toast( 'Choose at least one table, or untick Database.', 'error' ); return; }
			var backupFirst = form.elements.backup.checked;
			close();
			confirmDialog( t.confirmPush, 'Push to live' ).then( function ( ok ) {
				if ( ok ) {
					startJob( 'start_push', { slug: slug, components: components, tables: chosen, backup: backupFirst ? '1' : '0' }, 'staging_push' );
				}
			} );
		}
		form.addEventListener( 'submit', onSubmit );
		form.addEventListener( 'change', refresh );
		dialog.addEventListener( 'click', onClick );
	}

	/* ---------- Pre-backup scan ---------- */

	function table( rows ) {
		return '<table class="asb-mini-table">' + rows.map( function ( r ) {
			return '<tr>' + r.map( function ( c ) { return '<td>' + escapeHtml( c ) + '</td>'; } ).join( '' ) + '</tr>';
		} ).join( '' ) + '</table>';
	}

	function initScan() {
		var btn = $( '#asb-scan-btn' );
		var box = $( '#asb-scan-result' );
		if ( ! btn || ! box ) { return; }
		btn.addEventListener( 'click', function () {
			btn.disabled = true;
			box.hidden = false;
			box.innerHTML = '<div class="asb-scan-loading"><span class="dashicons dashicons-update"></span> Analyzing your site…</div>';
			post( 'scan', {} ).then( function ( r ) {
				var html = '<div class="asb-scan-head ' + ( r.ok ? 'is-ok' : 'is-warn' ) + '"><span class="dashicons dashicons-' + ( r.ok ? 'yes-alt' : 'warning' ) + '"></span>' +
					'<strong>' + ( r.ok ? 'Ready to back up' : 'Ready, with notes' ) + '</strong><span>Estimated size ' + escapeHtml( r.total ) + ' · ' + escapeHtml( r.free ) + ' free</span></div>';
				html += table( r.rows );
				if ( r.warnings.length ) {
					html += '<ul class="asb-scan-warnings">' + r.warnings.map( function ( w ) { return '<li>' + escapeHtml( w ) + '</li>'; } ).join( '' ) + '</ul>';
				}
				if ( r.large.length ) {
					html += '<h4>Largest files</h4>' + table( r.large );
				}
				if ( r.tables.length ) {
					html += '<h4>Largest tables</h4>' + table( r.tables );
				}
				box.innerHTML = html;
			} ).catch( function ( err ) {
				box.innerHTML = '<div class="asb-scan-head is-warn">' + escapeHtml( err.message ) + '</div>';
			} ).then( function () { btn.disabled = false; } );
		} );
	}

	/* ---------- Storage ---------- */

	function storageConfig( card ) {
		var data = {};
		$$( '[name^="storage["]', card ).forEach( function ( input ) {
			var key = input.name.replace( /^storage\[[^\]]+\]\[([^\]]+)\]$/, '$1' );
			data[ 'config[' + key + ']' ] = input.type === 'checkbox' ? ( input.checked ? '1' : '' ) : input.value;
		} );
		return data;
	}

	function initStorage() {
		document.addEventListener( 'click', function ( e ) {
			var copyBtn = e.target.closest( '[data-asb-copy]' );
			if ( copyBtn ) {
				var text = copyBtn.getAttribute( 'data-asb-copy' );
				( navigator.clipboard ? navigator.clipboard.writeText( text ) : Promise.reject() )
					.then( function () { toast( 'Copied to clipboard.' ); } )
					.catch( function () { window.prompt( 'Copy this:', text ); } );
				return;
			}
			var disconnectBtn = e.target.closest( '[data-asb-disconnect]' );
			if ( disconnectBtn ) {
				confirmDialog( 'Disconnect this account? Backups already stored there are not deleted.', 'Disconnect' ).then( function ( ok ) {
					if ( ! ok ) { return; }
					post( 'oauth_disconnect', { storage: disconnectBtn.getAttribute( 'data-asb-disconnect' ) } ).then( function ( res ) {
						toast( res.message );
						setTimeout( function () { window.location.reload(); }, 600 );
					} ).catch( function ( err ) { toast( err.message, 'error' ); } );
				} );
				return;
			}
			var testBtn = e.target.closest( '[data-asb-test]' );
			if ( testBtn ) {
				var card = testBtn.closest( '.asb-storage' );
				var result = $( '.asb-test-result', card );
				var data = storageConfig( card );
				data.storage = testBtn.getAttribute( 'data-asb-test' );
				testBtn.disabled = true;
				result.className = 'asb-test-result';
				result.textContent = 'Testing…';
				post( 'test_storage', data ).then( function ( res ) {
					result.className = 'asb-test-result is-ok';
					result.textContent = res.message;
				} ).catch( function ( err ) {
					result.className = 'asb-test-result is-error';
					result.textContent = err.message;
				} ).then( function () { testBtn.disabled = false; } );
				return;
			}
			var browseBtn = e.target.closest( '[data-asb-browse]' );
			if ( browseBtn ) {
				var id = browseBtn.getAttribute( 'data-asb-browse' );
				var list = $( '.asb-remote-list', browseBtn.closest( '.asb-storage' ) );
				list.hidden = false;
				list.innerHTML = '<div class="asb-scan-loading"><span class="dashicons dashicons-update"></span> Loading…</div>';
				post( 'remote_list', { storage: id } ).then( function ( res ) {
					if ( ! res.files.length ) {
						list.innerHTML = '<p class="asb-muted">No backups found in this storage.</p>';
						return;
					}
					list.innerHTML = '<table class="asb-mini-table">' + res.files.map( function ( f ) {
						var action = f.local
							? '<a class="asb-btn asb-btn-sm asb-btn-outline" href="' + restoreUrl( f.name ) + '">Restore</a>'
							: '<button type="button" class="asb-btn asb-btn-sm asb-btn-outline" data-asb-fetch="' + escapeHtml( f.name ) + '" data-storage="' + escapeHtml( id ) + '">Download to site</button>';
						return '<tr><td>' + escapeHtml( f.name ) + '</td><td>' + escapeHtml( f.date ) + '</td><td>' + escapeHtml( f.size ) + '</td><td class="asb-col-actions">' + action + '</td></tr>';
					} ).join( '' ) + '</table>';
				} ).catch( function ( err ) {
					list.innerHTML = '<p class="asb-test-result is-error">' + escapeHtml( err.message ) + '</p>';
				} );
			}
		} );
	}

	/* ---------- Tools ---------- */

	function initTools() {
		var form = $( '#asb-replace-form' );
		if ( form ) {
			form.addEventListener( 'submit', function ( e ) {
				e.preventDefault();
				var dry = form.elements.dry_run.checked;
				var go = function () {
					startJob( 'start_search_replace', { search: form.elements.search.value, replace: form.elements.replace.value, dry_run: dry ? '1' : '0' }, 'search_replace', $( 'button[type="submit"]', form ) );
				};
				if ( dry ) {
					go();
				} else {
					confirmDialog( t.confirmReplace, 'Replace now' ).then( function ( ok ) { if ( ok ) { go(); } } );
				}
			} );
		}

		var exportBtn = $( '#asb-export-settings' );
		if ( exportBtn ) {
			exportBtn.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				window.location.href = cfg.exportUrl + '&secrets=' + ( $( '#asb-export-secrets' ).checked ? '1' : '0' );
			} );
		}

		var importInput = $( '#asb-import-settings' );
		if ( importInput ) {
			importInput.addEventListener( 'change', function () {
				var file = importInput.files[ 0 ];
				if ( ! file ) { return; }
				file.text().then( function ( json ) {
					return confirmDialog( 'Replace your current settings with the ones in ' + file.name + '?', 'Import' ).then( function ( ok ) {
						if ( ! ok ) { return; }
						return post( 'import_settings', { json: json } ).then( function ( res ) {
							toast( res.message );
							setTimeout( function () { window.location.reload(); }, 800 );
						} );
					} );
				} ).catch( function ( err ) { toast( err.message, 'error' ); } ).then( function () { importInput.value = ''; } );
			} );
		}
	}

	/* ---------- Boot ---------- */

	document.addEventListener( 'DOMContentLoaded', function () {
		initDialogs();
		initBackupForm();
		initBackupTable();
		initUpload();
		initStaging();
		initScan();
		initStorage();
		initTools();

		// Resume a task that was still running when the page was (re)loaded.
		if ( cfg.active ) {
			runJob( cfg.active.job, cfg.active.secret, cfg.active.type );
			return;
		}
		// Open the restore dialog when linked to (?restore=file), e.g. after an upload.
		var match = /[?&]restore=([^&]+)/.exec( window.location.search );
		if ( match && $( '#asb-restore' ) ) {
			restore( decodeURIComponent( match[ 1 ] ) );
		}
		// Arrived from a staging site's "Push changes to live" button (?push=slug).
		var push = /[?&]push=([^&]+)/.exec( window.location.search );
		if ( push ) {
			var pushBtn = $( '[data-asb-push="' + decodeURIComponent( push[ 1 ] ).replace( /"/g, '' ) + '"]' );
			if ( pushBtn ) {
				openPush( pushBtn );
			} else {
				toast( 'That staging site was not found on this live site.', 'error' );
			}
		}
	} );
}() );
