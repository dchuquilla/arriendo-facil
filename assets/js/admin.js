/* global afAdmin */
( function ( $ ) {
	'use strict';

	// Mensajes de éxito/error: toast global (window.afToast, ver class-toast.php).
	// window.afNotify(message, type) queda disponible para el resto de scripts del panel.
	if ( ! window.afNotify ) {
		window.afNotify = function ( message, type ) {
			type = type || 'error';
			if ( window.afToast && typeof window.afToast[ type ] === 'function' ) {
				window.afToast[ type ]( String( message ) );
			} else {
				window.alert( String( message ) ); // eslint-disable-line no-alert
			}
		};
	}
	var notify = window.afNotify;

	// ── Upload manual lease version (.doc/.docx) via modal ─────────────────
	( function setupLeaseUploadModal() {
		var modalEl = document.getElementById( 'af-lease-upload-modal' );
		var titleEl = document.getElementById( 'af-lease-upload-modal-title' );
		var fileInputEl = document.getElementById( 'af-lease-upload-file' );
		var fileNameEl = document.getElementById( 'af-lease-upload-file-name' );
		var feedbackEl = document.getElementById( 'af-lease-upload-feedback' );
		var selectBtnEl = document.getElementById( 'af-lease-upload-select-btn' );
		var submitBtnEl = document.getElementById( 'af-lease-upload-submit' );

		var state = {
			leaseId: 0,
			nextVersion: 0,
			file: null,
		};

		function resetModalState() {
			state.leaseId = 0;
			state.nextVersion = 0;
			state.file = null;

			if ( fileInputEl ) {
				fileInputEl.value = '';
			}

			if ( titleEl ) {
				titleEl.textContent = 'Subir nueva version de contrato';
			}

			if ( fileNameEl ) {
				fileNameEl.textContent = 'Ningun archivo seleccionado.';
			}

			if ( feedbackEl ) {
				feedbackEl.textContent = '';
				feedbackEl.className = 'af-lease-upload-feedback';
			}

			if ( submitBtnEl ) {
				submitBtnEl.disabled = true;
				submitBtnEl.textContent = 'Subir version';
			}
		}

		function closeModal() {
			if ( ! modalEl ) {
				return;
			}

			modalEl.classList.remove( 'is-open' );
			modalEl.setAttribute( 'hidden', 'hidden' );
			document.body.classList.remove( 'af-modal-open' );
			resetModalState();
		}

		function openModal( leaseId, nextVersion ) {
			if ( ! modalEl ) {
				return;
			}

			// Close any open actions dropdown so it doesn't float above the modal
			// (the dropdown z-index is higher than the modal overlay).
			var openMenu = document.querySelector( '.af-lease-actions-menu[open]' );
			if ( openMenu ) {
				openMenu.removeAttribute( 'open' );
			}

			// GSAP applies transform:translateY(0) to .af-shell (the page wrapper),
			// which makes it the containing block for position:fixed descendants.
			// Moving the modal to <body> escapes that stacking context so it covers
			// the full viewport with the correct z-index.
			if ( modalEl.parentElement !== document.body ) {
				document.body.appendChild( modalEl );
			}

			state.leaseId = leaseId;
			state.nextVersion = nextVersion;

			if ( titleEl ) {
				titleEl.textContent = 'Subir version de contrato v' + String( nextVersion );
			}

			modalEl.removeAttribute( 'hidden' );
			modalEl.classList.add( 'is-open' );
			document.body.classList.add( 'af-modal-open' );
		}

		// Always register the open/close handlers — they delegate on document and
		// work even if the modal markup hasn't rendered yet (other admin pages).
		$( document ).on( 'click', '.af-open-upload-version-modal', function () {
			var leaseId = parseInt( String( this.getAttribute( 'data-lease-id' ) || '0' ), 10 );
			var nextVersion = parseInt( String( this.getAttribute( 'data-next-version' ) || '1' ), 10 );
			if ( ! leaseId ) {
				return;
			}

			openModal( leaseId, nextVersion > 0 ? nextVersion : 1 );
		} );

		$( document ).on( 'click', '[data-af-close-upload-modal]', function () {
			closeModal();
		} );

		if ( ! modalEl || !fileInputEl || !fileNameEl || !feedbackEl || !selectBtnEl || !submitBtnEl ) {
			return;
		}

		document.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key && modalEl && !modalEl.hasAttribute( 'hidden' ) ) {
				closeModal();
			}
		} );

		selectBtnEl.addEventListener( 'click', function () {
			fileInputEl.click();
		} );

		fileInputEl.addEventListener( 'change', function () {
			var file = fileInputEl.files && fileInputEl.files[0] ? fileInputEl.files[0] : null;
			state.file = file;

			if ( file ) {
				fileNameEl.textContent = file.name;
				submitBtnEl.disabled = false;
				feedbackEl.textContent = '';
				feedbackEl.className = 'af-lease-upload-feedback';
				return;
			}

			fileNameEl.textContent = 'Ningun archivo seleccionado.';
			submitBtnEl.disabled = true;
		} );

		submitBtnEl.addEventListener( 'click', function () {
			if ( ! state.leaseId || ! state.file ) {
				feedbackEl.textContent = 'Selecciona primero un archivo Word (.doc o .docx).';
				feedbackEl.className = 'af-lease-upload-feedback af-lease-upload-feedback-error';
				return;
			}

			submitBtnEl.disabled = true;
			submitBtnEl.textContent = 'Subiendo...';
			feedbackEl.textContent = '';
			feedbackEl.className = 'af-lease-upload-feedback';

			var data = new FormData();
			data.append( 'action', 'af_upload_lease_contract_version' );
			data.append( 'nonce', afAdmin.leaseNonce );
			data.append( 'lease_id', String( state.leaseId ) );
			data.append( 'lease_contract_file', state.file );

			fetch( afAdmin.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body: data,
			} )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( payload ) {
					if ( payload && payload.success ) {
						feedbackEl.textContent = ( payload.data && payload.data.message ) ? payload.data.message : 'Version subida correctamente.';
						feedbackEl.className = 'af-lease-upload-feedback af-lease-upload-feedback-success';
						window.setTimeout( function () {
							window.location.reload();
						}, 500 );
						return;
					}

					feedbackEl.textContent = payload && payload.data && payload.data.message ? payload.data.message : 'No se pudo subir la nueva version.';
					feedbackEl.className = 'af-lease-upload-feedback af-lease-upload-feedback-error';
					submitBtnEl.disabled = false;
					submitBtnEl.textContent = 'Subir version';
				} )
				.catch( function () {
					feedbackEl.textContent = 'La solicitud fallo.';
					feedbackEl.className = 'af-lease-upload-feedback af-lease-upload-feedback-error';
					submitBtnEl.disabled = false;
					submitBtnEl.textContent = 'Subir version';
				} );
		} );
	} )();

	// ── Change lease status ─────────────────────────────────────────────────
	$( document ).on( 'click', '.af-approve-lease-document', function () {
		var $btn = $( this );
		if ( $btn.is( ':disabled' ) ) {
			return;
		}

		var leaseId = parseInt( String( $btn.data( 'lease-id' ) || 0 ), 10 );
		var activeVersion = parseInt( String( $btn.data( 'active-version' ) || 1 ), 10 );

		if ( ! leaseId ) {
			notify( 'Contrato invalido.' );
			return;
		}

		if ( ! window.confirm( '¿Aprobar la version activa v' + activeVersion + ' y convertirla a PDF protegido con contrasena fija de seguridad?' ) ) {
			return;
		}

		$btn.prop( 'disabled', true ).text( 'Aprobando...' );

		$.post( afAdmin.ajaxUrl, {
			action: 'af_approve_lease_contract',
			nonce: afAdmin.leaseNonce,
			lease_id: leaseId,
		} )
			.done( function ( response ) {
				if ( response && response.success ) {
					notify( response.data && response.data.message ? response.data.message : 'Documento aprobado correctamente.', 'success' );
					setTimeout( function () { window.location.reload(); }, 1200 );
				} else {
					notify( response && response.data && response.data.message ? response.data.message : 'No se pudo aprobar el documento.' );
				}
			} )
			.fail( function () {
				notify( 'La solicitud fallo.' );
			} )
			.always( function () {
				$btn.prop( 'disabled', false ).text( 'Aprobar documento' );
			} );
	} );

	$( document ).on( 'click', '.af-change-lease-status', function () {
		var $btn = $( this );
		var leaseId = $btn.data( 'lease-id' );
		var status = $btn.data( 'status' );

		$btn.prop( 'disabled', true );

		$.post( afAdmin.ajaxUrl, {
			action: 'af_update_lease',
			nonce: afAdmin.leaseNonce,
			lease_id: leaseId,
			status: status,
		} )
			.done( function ( response ) {
				if ( response.success ) {
					window.location.reload();
				} else {
					notify( response.data && response.data.message ? response.data.message : 'Error al actualizar el contrato.' );
				}
			} )
			.fail( function () {
				notify( 'La solicitud fallo.' );
			} )
			.always( function () {
				$btn.prop( 'disabled', false );
			} );
	} );

	// ── Generate review test link (one click from leases table) ─────────────
	$( document ).on( 'click', '.af-generate-review-test-link', function () {
		var $btn = $( this );
		var leaseId = parseInt( String( $btn.data( 'lease-id' ) || 0 ), 10 );
		var reviewerType = String( $btn.attr( 'data-reviewer-type' ) || '' );
		var $output = $( '.af-review-test-link-output[data-lease-id="' + leaseId + '"]' );
		var originalText = $btn.text();

		if ( ! leaseId ) {
			notify( 'Contrato invalido.' );
			return;
		}

		if ( 'tenant' !== reviewerType && 'owner' !== reviewerType ) {
			notify( 'Tipo de revisor invalido.' );
			return;
		}

		$btn.prop( 'disabled', true ).text( 'Generando...' );

		$.post( afAdmin.ajaxUrl, {
			action: 'af_generate_review_test_link',
			nonce: afAdmin.leaseNonce,
			lease_id: leaseId,
			reviewer_type: reviewerType,
		} )
			.done( function ( response ) {
				var link = response && response.success && response.data ? response.data.review_url : '';
				var expiresAt = response && response.success && response.data ? ( response.data.expires_at || '' ) : '';
				var reviewerLabel = 'tenant' === reviewerType ? 'Inquilino' : 'Propietario';

				if ( ! response || ! response.success || ! link ) {
					var errorMessage = response && response.data && response.data.message ? response.data.message : 'No se pudo generar el enlace de prueba.';
					if ( $output.length ) {
						$output
							.show()
							.css( { borderColor: '#f2c4c2', background: '#fbeceb', color: '#b03a36' } )
							.text( errorMessage );
					}
					return;
				}

				if ( navigator.clipboard && navigator.clipboard.writeText ) {
					navigator.clipboard.writeText( link ).catch( function () {
						// Clipboard may be blocked by browser permissions.
					} );
				}

				if ( $output.length ) {
					$output
						.show()
						.css( { borderColor: '#9cc3c0', background: '#eaf4f2', color: '#1f5a52' } )
						.html(
							'<strong>Enlace generado y copiado (' + reviewerLabel + '):</strong><br>' +
							'<a href="' + encodeURI( link ) + '" target="_blank" rel="noopener noreferrer">Abrir reseña</a><br>' +
							'<span style="word-break:break-all;">' + link + '</span>' +
							( expiresAt ? '<br><small>Expira: ' + expiresAt + ' UTC</small>' : '' )
						);
				}
			} )
			.fail( function () {
				if ( $output.length ) {
					$output
						.show()
						.css( { borderColor: '#f2c4c2', background: '#fbeceb', color: '#b03a36' } )
						.text( 'La solicitud fallo.' );
				}
			} )
			.always( function () {
				$btn.prop( 'disabled', false ).text( originalText );
			} );
	} );

	// ── Update cleaning request status ──────────────────────────────────────
	$( document ).on( 'click', '.af-update-cleaning', function () {
		var $btn = $( this );
		var requestId = $btn.data( 'request-id' );
		var status = $btn.data( 'status' );

		$btn.prop( 'disabled', true );

		$.post( afAdmin.ajaxUrl, {
			action: 'af_update_cleaning_request',
			nonce: afAdmin.cleaningNonce,
			request_id: requestId,
			status: status,
		} )
			.done( function ( response ) {
				if ( response.success ) {
					window.location.reload();
				} else {
					notify( response.data && response.data.message ? response.data.message : 'Error.' );
				}
			} )
			.fail( function () {
				notify( 'La solicitud fallo.' );
			} )
			.always( function () {
				$btn.prop( 'disabled', false );
			} );
	} );

	// ── Create cleaning request with owner-based filtering ──────────────────
	$( document ).on( 'click', '#af-new-cleaning-request', function () {
		$( '#af-cleaning-request-form-card' ).show();
		$( '#af_cleaning_owner_select' ).trigger( 'focus' );
	} );

	$( document ).on( 'click', '#af-cancel-cleaning-request', function () {
		var formEl = document.getElementById( 'af-cleaning-request-form' );
		if ( formEl ) {
			formEl.reset();
		}

		resetCleaningRequestFilters();
		$( '#af-cleaning-request-form-card' ).hide();
	} );

	$( document ).on( 'input', '#af_cleaning_owner_search', function () {
		filterOwnersAndCleaningServices();
	} );

	$( document ).on( 'change', '#af_cleaning_owner_select', function () {
		filterOwnerAccommodations();
	} );

	$( document ).on( 'submit', '#af-cleaning-request-form', function ( event ) {
		event.preventDefault();

		var formEl = this;
		var $form = $( formEl );
		var $submit = $form.find( '#af-cleaning-request-submit' );
		var ownerText = $( '#af_cleaning_owner_select option:selected' ).text() || '';
		var serviceText = $( '#af_cleaning_service_select option:selected' ).text() || '';
		var baseNotes = $( '#af_cleaning_notes' ).val() || '';
		var computedNotes = baseNotes;

		if ( ! formEl.checkValidity() ) {
			formEl.reportValidity();
			return;
		}

		if ( ownerText ) {
			computedNotes += ( computedNotes ? '\n' : '' ) + 'Owner: ' + ownerText;
		}

		if ( serviceText ) {
			computedNotes += ( computedNotes ? '\n' : '' ) + 'Cleaning service: ' + serviceText;
		}

		$submit.prop( 'disabled', true );

		$.post( afAdmin.ajaxUrl, {
			action: 'af_create_cleaning_request',
			nonce: afAdmin.cleaningNonce,
			accommodation_id: $( '#af_cleaning_accommodation_id' ).val(),
			requested_date: $( '#af_cleaning_requested_date' ).val(),
			notes: computedNotes
		} )
			.done( function ( response ) {
				if ( response && response.success ) {
					var requestId = response.data && response.data.id ? parseInt( response.data.id, 10 ) : 0;

					if ( requestId > 0 ) {
						var contractUrl = afAdmin.ajaxUrl
							+ '?action=af_generate_cleaning_contract_word'
							+ '&nonce=' + encodeURIComponent( afAdmin.cleaningNonce || '' )
							+ '&request_id=' + encodeURIComponent( String( requestId ) );

						var win = window.open( contractUrl, '_blank' );

						if ( ! win ) {
							window.location.href = contractUrl;
							return;
						}
					}

					window.setTimeout( function () {
						window.location.reload();
					}, 350 );
					return;
				}

				notify( response && response.data && response.data.message ? response.data.message : 'No se pudo crear la solicitud de limpieza.' );
			} )
			.fail( function () {
				notify( 'La solicitud fallo.' );
			} )
			.always( function () {
				$submit.prop( 'disabled', false );
			} );
	} );

	function filterOwnersAndCleaningServices() {
		var term = String( $( '#af_cleaning_owner_search' ).val() || '' ).toLowerCase().trim();
		var ownerSelect = document.getElementById( 'af_cleaning_owner_select' );
		var serviceSelect = document.getElementById( 'af_cleaning_service_select' );
		var i;

		if ( ownerSelect ) {
			for ( i = 0; i < ownerSelect.options.length; i++ ) {
				var ownerOption = ownerSelect.options[ i ];
				if ( ! ownerOption.value ) {
					ownerOption.hidden = false;
					continue;
				}

				var ownerName = String( ownerOption.getAttribute( 'data-owner-name' ) || '' );
				var ownerRuc = String( ownerOption.getAttribute( 'data-owner-ruc' ) || '' );
				var ownerVisible = ! term || ownerName.indexOf( term ) !== -1 || ownerRuc.indexOf( term ) !== -1;
				ownerOption.hidden = ! ownerVisible;
			}

			if ( ownerSelect.selectedIndex >= 0 && ownerSelect.options[ ownerSelect.selectedIndex ] && ownerSelect.options[ ownerSelect.selectedIndex ].hidden ) {
				ownerSelect.value = '';
			}
		}

		if ( serviceSelect ) {
			for ( i = 0; i < serviceSelect.options.length; i++ ) {
				var serviceOption = serviceSelect.options[ i ];
				if ( ! serviceOption.value ) {
					serviceOption.hidden = false;
					continue;
				}

				var serviceName = String( serviceOption.getAttribute( 'data-company-name' ) || '' );
				var serviceRuc = String( serviceOption.getAttribute( 'data-company-ruc' ) || '' );
				var serviceVisible = ! term || serviceName.indexOf( term ) !== -1 || serviceRuc.indexOf( term ) !== -1;
				serviceOption.hidden = ! serviceVisible;
			}

			if ( serviceSelect.selectedIndex >= 0 && serviceSelect.options[ serviceSelect.selectedIndex ] && serviceSelect.options[ serviceSelect.selectedIndex ].hidden ) {
				serviceSelect.value = '';
			}
		}

		filterOwnerAccommodations();
	}

	function filterOwnerAccommodations() {
		var accommodationSelect = document.getElementById( 'af_cleaning_accommodation_id' );
		var i;

		if ( ! accommodationSelect ) {
			return;
		}

		for ( i = 0; i < accommodationSelect.options.length; i++ ) {
			var accommodationOption = accommodationSelect.options[ i ];
			accommodationOption.hidden = false;
		}
	}

	function resetCleaningRequestFilters() {
		var ownerSearch = document.getElementById( 'af_cleaning_owner_search' );
		var ownerSelect = document.getElementById( 'af_cleaning_owner_select' );
		var accommodationSelect = document.getElementById( 'af_cleaning_accommodation_id' );
		var serviceSelect = document.getElementById( 'af_cleaning_service_select' );
		var i;

		if ( ownerSearch ) {
			ownerSearch.value = '';
		}

		if ( ownerSelect ) {
			ownerSelect.value = '';
			for ( i = 0; i < ownerSelect.options.length; i++ ) {
				ownerSelect.options[ i ].hidden = false;
			}
		}

		if ( accommodationSelect ) {
			accommodationSelect.value = '';
			for ( i = 0; i < accommodationSelect.options.length; i++ ) {
				accommodationSelect.options[ i ].hidden = false;
			}
		}

		if ( serviceSelect ) {
			serviceSelect.value = '';
			for ( i = 0; i < serviceSelect.options.length; i++ ) {
				serviceSelect.options[ i ].hidden = false;
			}
		}
	}

	// Submit new owner contact form (admin page).
	$( document ).on( 'submit', '#af-owner-contact-form', function ( e ) {
        e.preventDefault();

        var $form = $( this );
        var $submit = $form.find( '#af-owner-contact-submit' );
        submitOwnerContactForm( $form, $submit );
    } );

	// Submit owner contact data via AJAX and keep UX smooth in new-contact mode.
	function submitOwnerContactForm( $form, $submit ) {
        var formEl = $form.get( 0 );
        var idEl = document.getElementById( 'af_owner_id' );
		var formData;
		var requiredDocumentsValidation;
		var fileValidation;
		var params = new URLSearchParams( window.location.search );
		var isNewMode = params.get( 'action' ) === 'new';
        if ( ! validateOwnerDocumentField() ) {
            if ( idEl ) {
                idEl.reportValidity();
                idEl.focus();
            }
            return;
        }

        if ( formEl && ! formEl.checkValidity() ) {
            formEl.reportValidity();
            return;
        }

		requiredDocumentsValidation = validateRequiredOwnerDocuments( formEl );
		if ( ! requiredDocumentsValidation.valid ) {
			notify( requiredDocumentsValidation.message );
			return;
		}

		fileValidation = validateOwnerUploadSize( formEl );
		if ( ! fileValidation.valid ) {
			notify( fileValidation.message );
			return;
		}

        $submit.prop( 'disabled', true );

		formData = new FormData( formEl );
		formData.set( 'action', 'af_send_owner_contact' );
		formData.set( 'nonce', afAdmin.ownerContactNonce || formData.get( 'nonce' ) || '' );

        $.ajax( {
            url: afAdmin.ajaxUrl,
            method: 'POST',
            dataType: 'json',
			data: formData,
			processData: false,
			contentType: false,
        } )
            .done( function ( response ) {
                if ( response && response.success ) {
					var msg = response.data && response.data.message ? response.data.message : 'Propietario registrado correctamente.';
					var emailSent = ! response.data || response.data.email_sent !== false;

                    if ( isNewMode && formEl ) {
						refreshOwnerContactsTable();
						formEl.reset();

						if ( idEl ) {
							idEl.setCustomValidity( '' );
						}

						// Re-apply dynamic field rules after reset.
						var ownerTypeEl = document.getElementById( 'af_owner_id_type' );
						if ( ownerTypeEl ) {
							ownerTypeEl.dispatchEvent( new Event( 'change' ) );
						}

						var legalNoRadio = document.querySelector( 'input[name="has_legal_agent"][value="0"]' );
						if ( legalNoRadio ) {
							legalNoRadio.checked = true;
							legalNoRadio.dispatchEvent( new Event( 'change' ) );
						}

						showOwnerContactNotice( emailSent ? 'success' : 'warning', msg );
						return;
					}

					var paged = params.get( 'paged' );
					var target = 'admin.php?page=af-owner-contacts';

					if ( paged ) {
						target += '&paged=' + encodeURIComponent( paged );
					}

					window.location.href = target;
                } else {
					notify( response && response.data && response.data.message ? response.data.message : 'Error al enviar el mensaje.' );
                }
            } )
			.fail( function ( xhr ) {
				var body = ( xhr && typeof xhr.responseText === 'string' ) ? xhr.responseText.trim() : '';

				if ( xhr.status === 413 ) {
					notify( 'Solicitud fallida (413): la carga es demasiado grande para los limites del servidor. Reduce el tamano de archivo o aumenta Nginx client_max_body_size y PHP post_max_size.' );
					return;
				}

				if ( xhr.status === 400 && body === '0' ) {
					notify( 'Solicitud fallida (400): admin-ajax no recibio una accion valida o tu sesion expiro. Recarga la pagina e intenta nuevamente.' );
					return;
				}

				if ( xhr.status === 403 && body === '-1' ) {
					notify( 'El nonce es invalido o expiro. Recarga la pagina e intenta nuevamente.' );
					return;
				}

				notify( 'Solicitud fallida (' + xhr.status + '): ' + ( body || 'sin detalles' ) );
			} )
            .always( function () {
                $submit.prop( 'disabled', false );
            } );
    }

	function validateOwnerUploadSize( formEl ) {
		var maxFileBytes = parseInt( afAdmin.ownerMaxFileBytes, 10 ) || ( 10 * 1024 * 1024 );
		var maxTotalBytes = parseInt( afAdmin.ownerMaxTotalBytes, 10 ) || ( 8 * 1024 * 1024 );
		var safeTotalBytes = parseInt( afAdmin.ownerSafeTotalBytes, 10 ) || maxTotalBytes;
		var safetyMarginBytes = 128 * 1024;
		var effectiveTotalLimit = Math.max( 1, Math.min( maxTotalBytes, safeTotalBytes ) - safetyMarginBytes );
		var fieldNames = [
			'owner_bank_statement_pdf',
			'owner_police_record_pdf',
			'owner_additional_sensitive_pdf'
		];
		var totalBytes = 0;
		var i;

		for ( i = 0; i < fieldNames.length; i++ ) {
			var fileInput = formEl.querySelector( 'input[name="' + fieldNames[ i ] + '"]' );
			var file;

			if ( ! fileInput || ! fileInput.files || ! fileInput.files.length ) {
				continue;
			}

			file = fileInput.files[0];
			totalBytes += file.size;

			if ( file.size > maxFileBytes ) {
				return {
					valid: false,
					message: 'El archivo "' + file.name + '" supera el limite permitido. Maximo por archivo: ' + formatBytes( maxFileBytes ) + '.'
				};
			}
		}

		if ( totalBytes > effectiveTotalLimit ) {
			return {
				valid: false,
				message: 'La suma de archivos excede el limite del servidor (' + formatBytes( effectiveTotalLimit ) + '). Reduce tamano o sube menos archivos.'
			};
		}

		return { valid: true, message: '' };
	}

	function validateRequiredOwnerDocuments( formEl ) {
		var fieldNames = [
			'owner_bank_statement_pdf',
			'owner_police_record_pdf',
			'owner_additional_sensitive_pdf'
		];
		var uploadedCount = 0;
		var i;

		for ( i = 0; i < fieldNames.length; i++ ) {
			var fileInput = formEl.querySelector( 'input[name="' + fieldNames[ i ] + '"]' );

			if ( fileInput && fileInput.files && fileInput.files.length ) {
				uploadedCount++;
			}
		}

		if ( uploadedCount !== fieldNames.length ) {
			return {
				valid: false,
				message: 'Debes subir los 3 documentos PDF obligatorios antes de registrar al propietario.'
			};
		}

		return { valid: true, message: '' };
	}

	function formatBytes( bytes ) {
		if ( bytes <= 0 ) {
			return '0 B';
		}

		if ( bytes < 1024 * 1024 ) {
			return ( bytes / 1024 ).toFixed( 1 ) + ' KB';
		}

		return ( bytes / ( 1024 * 1024 ) ).toFixed( 1 ) + ' MB';
	}

	// Render a runtime notice above the owner contact form.
	function showOwnerContactNotice( type, text ) {
		var formEl = document.getElementById( 'af-owner-contact-form' );
		if ( ! formEl ) {
			return;
		}

		var existingNotice = document.getElementById( 'af-owner-contact-runtime-notice' );
		if ( existingNotice ) {
			existingNotice.parentNode.removeChild( existingNotice );
		}

		var noticeEl = document.createElement( 'div' );
		noticeEl.id = 'af-owner-contact-runtime-notice';
		var noticeType = type === 'success' ? 'notice-success' : ( type === 'warning' ? 'notice-warning' : 'notice-error' );
		noticeEl.className = 'notice is-dismissible ' + noticeType;
		noticeEl.innerHTML = '<p>' + text + '</p>';

		var cardEl = formEl.closest( '.card' );
		if ( cardEl ) {
			cardEl.insertBefore( noticeEl, formEl );
		}
	}

	// Refresh only owner contacts table body from server-rendered HTML.
	function refreshOwnerContactsTable() {
		var $tableBody = $( '.wp-list-table.widefat.fixed.striped tbody' ).first();
		if ( ! $tableBody.length ) {
			return;
		}

		$.get( window.location.href )
			.done( function ( html ) {
				var $doc = $( '<div></div>' ).append( $.parseHTML( html ) );
				var $newBody = $doc.find( '.wp-list-table.widefat.fixed.striped tbody' ).first();

				if ( $newBody.length ) {
					$tableBody.html( $newBody.html() );
				}
			} );
	}

	// Disable owner account from owner contacts table.
	$( document ).on( 'click', '.af-disable-owner', function () {
		var $btn = $( this );
		var userId = parseInt( $btn.data( 'user-id' ), 10 );
		var $row = $btn.closest( 'tr' );

		if ( ! userId ) {
			notify( 'Usuario invalido.' );
			return;
		}

		if ( ! window.confirm( '¿Deshabilitar esta cuenta? El usuario ya no podra iniciar sesion.' ) ) {
			return;
		}

		$btn.prop( 'disabled', true );

		$.post( afAdmin.ajaxUrl, {
			action: 'af_disable_owner_account',
			nonce: afAdmin.ownerContactNonce,
			user_id: userId,
		} )
			.done( function ( response ) {
				if ( response && response.success ) {
					$row.find( '.af-contact-status' ).text( response.data && response.data.contact_status ? response.data.contact_status : 'inactivo' );
					$row.find( '.af-account-status' ).text( response.data && response.data.account_status ? response.data.account_status : 'deshabilitado' );
					$row.find( '.af-account-actions' ).html( '<span class="description">-</span>' );
					return;
				}

				notify( response && response.data && response.data.message ? response.data.message : 'No se pudo deshabilitar la cuenta.' );
			} )
			.fail( function () {
				notify( 'La solicitud fallo.' );
			} )
			.always( function () {
				$btn.prop( 'disabled', false );
			} );
	} );

	// Init owner + legal-agent form validation rules (owner contacts page).
	function initOwnerContactDocumentRules() {
        var typeEl = document.getElementById( 'af_owner_id_type' );
        var idEl = document.getElementById( 'af_owner_id' );
		var legalTypeEl = document.getElementById( 'af_legal_agent_id_type' );
		var legalIdEl = document.getElementById( 'af_legal_agent_id' );
		var legalFieldsEl = document.getElementById( 'af-legal-agent-fields' );
		var legalNameEl = document.getElementById( 'af_legal_agent_name' );
		var legalPhoneEl = document.getElementById( 'af_legal_agent_phone' );
		var legalEmailEl = document.getElementById( 'af_legal_agent_email' );
		var legalAgentRadios = document.querySelectorAll( 'input[name="has_legal_agent"]' );
		var formEl = document.getElementById( 'af-owner-contact-form' );

        if ( ! typeEl || ! idEl ) {
            return;
        }

		// Keep passport values uppercase while typing.
		function enforceUppercase() {
            idEl.value = idEl.value.toUpperCase();
        }

		// Apply HTML constraints according to selected owner document type.
        function applyRules() {
            idEl.removeEventListener( 'input', enforceUppercase );

            if ( typeEl.value === 'cedula' ) {
                idEl.setAttribute( 'pattern', '^[0-9]{10}$' );
                idEl.setAttribute( 'minlength', '10' );
                idEl.setAttribute( 'maxlength', '10' );
                idEl.setAttribute( 'title', 'Cedula: exactamente 10 digitos numericos' );
                return;
            }

            if ( typeEl.value === 'ruc' ) {
                idEl.setAttribute( 'pattern', '^[0-9]{13}$' );
                idEl.setAttribute( 'minlength', '13' );
                idEl.setAttribute( 'maxlength', '13' );
                idEl.setAttribute( 'title', 'RUC: exactamente 13 digitos numericos' );
                return;
            }

            idEl.setAttribute( 'pattern', '^[A-Za-z0-9]{6,15}$' );
            idEl.setAttribute( 'minlength', '6' );
            idEl.setAttribute( 'maxlength', '15' );
            idEl.setAttribute( 'title', 'Pasaporte: alfanumerico de 6 a 15 caracteres' );
            idEl.addEventListener( 'input', enforceUppercase );
						enforceUppercase();
        }

		// Keep legal-agent passport values uppercase while typing.
		function enforceLegalUppercase() {
			if ( legalIdEl ) {
				legalIdEl.value = legalIdEl.value.toUpperCase();
			}
		}

		// Apply HTML constraints according to selected legal-agent document type.
		function applyLegalIdRules() {
			if ( ! legalTypeEl || ! legalIdEl ) {
				return;
			}

			legalIdEl.removeEventListener( 'input', enforceLegalUppercase );

			if ( legalTypeEl.value === 'cedula' ) {
				legalIdEl.setAttribute( 'pattern', '^[0-9]{10}$' );
				legalIdEl.setAttribute( 'minlength', '10' );
				legalIdEl.setAttribute( 'maxlength', '10' );
				legalIdEl.setAttribute( 'title', 'Cedula: exactamente 10 digitos numericos' );
				return;
			}

			if ( legalTypeEl.value === 'ruc' ) {
				legalIdEl.setAttribute( 'pattern', '^[0-9]{13}$' );
				legalIdEl.setAttribute( 'minlength', '13' );
				legalIdEl.setAttribute( 'maxlength', '13' );
				legalIdEl.setAttribute( 'title', 'RUC: exactamente 13 digitos numericos' );
				return;
			}

			legalIdEl.setAttribute( 'pattern', '^[A-Za-z0-9]{6,15}$' );
			legalIdEl.setAttribute( 'minlength', '6' );
			legalIdEl.setAttribute( 'maxlength', '15' );
			legalIdEl.setAttribute( 'title', 'Pasaporte: alfanumerico de 6 a 15 caracteres' );
			legalIdEl.addEventListener( 'input', enforceLegalUppercase );
			enforceLegalUppercase();
		}

		// Check whether the user selected "Yes" for legal agent.
		function hasLegalAgentSelected() {
			var i;

			for ( i = 0; i < legalAgentRadios.length; i++ ) {
				if ( legalAgentRadios[ i ].checked && legalAgentRadios[ i ].value === '1' ) {
					return true;
				}
			}

			return false;
		}

		// Toggle required attributes for legal-agent fields.
		function setLegalRequired( required ) {
			if ( legalNameEl ) {
				legalNameEl.required = required;
			}
			if ( legalTypeEl ) {
				legalTypeEl.required = required;
			}
			if ( legalIdEl ) {
				legalIdEl.required = required;
			}
			if ( legalPhoneEl ) {
				legalPhoneEl.required = required;
			}
			if ( legalEmailEl ) {
				legalEmailEl.required = required;
			}
		}

		// Reset legal-agent field values when the section is hidden.
		function clearLegalFields() {
			if ( legalNameEl ) {
				legalNameEl.value = '';
			}
			if ( legalTypeEl ) {
				legalTypeEl.value = 'cedula';
			}
			if ( legalIdEl ) {
				legalIdEl.value = '';
			}
			if ( legalPhoneEl ) {
				legalPhoneEl.value = '';
			}
			if ( legalEmailEl ) {
				legalEmailEl.value = '';
			}

			applyLegalIdRules();
		}

		// Enforce numeric-only input for legal-agent phone.
		function enforceLegalPhoneNumeric() {
			if ( legalPhoneEl ) {
				legalPhoneEl.value = legalPhoneEl.value.replace( /[^0-9]/g, '' );
			}
		}

		// Show/hide legal-agent section and update related constraints.
		function toggleLegalAgentFields() {
			if ( ! legalFieldsEl ) {
				return;
			}

			if ( hasLegalAgentSelected() ) {
				legalFieldsEl.style.display = '';
				setLegalRequired( true );
				applyLegalIdRules();
				return;
			}

			legalFieldsEl.style.display = 'none';
			setLegalRequired( false );
			clearLegalFields();
		}

        typeEl.addEventListener( 'change', function () {
			idEl.value = '';
            applyRules();
            validateOwnerDocumentField();
        } );
				idEl.addEventListener( 'input', function () {
					validateOwnerDocumentField();
				} );

		if ( legalTypeEl ) {
			legalTypeEl.addEventListener( 'change', function () {
				if ( legalIdEl ) {
					legalIdEl.value = '';
				}
				applyLegalIdRules();
			} );
		}

		if ( legalPhoneEl ) {
			legalPhoneEl.addEventListener( 'input', enforceLegalPhoneNumeric );
		}

		var radioIndex;
		for ( radioIndex = 0; radioIndex < legalAgentRadios.length; radioIndex++ ) {
			legalAgentRadios[ radioIndex ].addEventListener( 'change', toggleLegalAgentFields );
		}

		if ( formEl ) {
			formEl.addEventListener( 'submit', function () {
				applyRules();
				toggleLegalAgentFields();
				if ( hasLegalAgentSelected() ) {
					applyLegalIdRules();
				}
			} );
		}

        applyRules();
		toggleLegalAgentFields();
    }

	// Show owner and legal-agent details in modal (owner contacts table).
	function initLegalAgentModal() {
		var modalEl = document.getElementById( 'af-legal-agent-modal' );

		if ( ! modalEl ) {
			return;
		}

		var ownerNameEl = modalEl.querySelector( '[data-af-field="owner-name"]' );
		var ownerIdEl = modalEl.querySelector( '[data-af-field="owner-id"]' );
		var ownerEmailEl = modalEl.querySelector( '[data-af-field="owner-email"]' );
		var ownerAccommodationsEl = modalEl.querySelector( '[data-af-field="owner-accommodations"]' );
		var legalSectionEl = modalEl.querySelector( '[data-af-legal-agent-section]' );
		var legalNameEl = modalEl.querySelector( '[data-af-field="legal-name"]' );
		var legalIdEl = modalEl.querySelector( '[data-af-field="legal-id"]' );
		var legalPhoneEl = modalEl.querySelector( '[data-af-field="legal-phone"]' );
		var legalEmailEl = modalEl.querySelector( '[data-af-field="legal-email"]' );

		// Normalize empty values to a fallback for modal display.
		function safeText( value ) {
			var text = value ? String( value ).trim() : '';
			return text || '-';
		}

		// Fill and open owner-details modal using clicked button dataset.
		function openModal( triggerEl ) {
			var ownerIdType = safeText( triggerEl.getAttribute( 'data-owner-id-type' ) );
			var ownerIdNumber = safeText( triggerEl.getAttribute( 'data-owner-id' ) );
			var hasLegalAgent = triggerEl.getAttribute( 'data-has-legal-agent' ) === '1';
			var accommodationsRaw = String( triggerEl.getAttribute( 'data-owner-accommodations' ) || '' ).trim();
			var accommodationsText = '-';
			var parsedAccommodations;

			ownerNameEl.textContent = safeText( triggerEl.getAttribute( 'data-owner-name' ) );
			ownerIdEl.textContent = ownerIdType + ': ' + ownerIdNumber;
			ownerEmailEl.textContent = safeText( triggerEl.getAttribute( 'data-owner-email' ) );

			if ( accommodationsRaw ) {
				try {
					parsedAccommodations = JSON.parse( accommodationsRaw );
					if ( Array.isArray( parsedAccommodations ) && parsedAccommodations.length ) {
						accommodationsText = parsedAccommodations.join( ', ' );
					}
				} catch ( error ) {
					accommodationsText = accommodationsRaw;
				}
			}

			if ( ownerAccommodationsEl ) {
				ownerAccommodationsEl.textContent = accommodationsText;
			}

			if ( legalSectionEl ) {
				legalSectionEl.style.display = hasLegalAgent ? '' : 'none';
			}

			if ( hasLegalAgent ) {
				legalNameEl.textContent = safeText( triggerEl.getAttribute( 'data-legal-agent-name' ) );
				legalIdEl.textContent = safeText( triggerEl.getAttribute( 'data-legal-agent-id-type' ) ) + ': ' + safeText( triggerEl.getAttribute( 'data-legal-agent-id' ) );
				legalPhoneEl.textContent = safeText( triggerEl.getAttribute( 'data-legal-agent-phone' ) );
				legalEmailEl.textContent = safeText( triggerEl.getAttribute( 'data-legal-agent-email' ) );
			}

			modalEl.hidden = false;
			document.body.classList.add( 'af-modal-open' );
		}

		// Close modal and restore body scrolling.
		function closeModal() {
			modalEl.hidden = true;
			document.body.classList.remove( 'af-modal-open' );
		}

		$( document ).on( 'click', '.af-open-owner-details-modal', function () {
			openModal( this );
		} );

		$( modalEl ).on( 'click', '[data-af-close-modal="1"]', function () {
			closeModal();
		} );

		document.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Escape' && ! modalEl.hidden ) {
				closeModal();
			}
		} );
	}

	// Validate owner document field before submitting owner contact form.
	function validateOwnerDocumentField() {
        var typeEl = document.getElementById( 'af_owner_id_type' );
        var idEl = document.getElementById( 'af_owner_id' );

        if ( ! typeEl || ! idEl ) {
            return true;
        }

        var type = ( typeEl.value || '' ).trim();
        var value = ( idEl.value || '' ).trim();
        var ok = true;
        var msg = '';

        if ( type === 'cedula' ) {
            ok = /^[0-9]{10}$/.test( value );
            msg = 'Cedula: exactamente 10 digitos numericos.';
        } else if ( type === 'ruc' ) {
            ok = /^[0-9]{13}$/.test( value );
            msg = 'RUC: exactamente 13 digitos numericos.';
        } else if ( type === 'pasaporte' ) {
            ok = /^[A-Za-z0-9]{6,15}$/.test( value );
            msg = 'Pasaporte: alfanumerico de 6 a 15 caracteres.';
        } else {
            ok = false;
            msg = 'Seleccione un tipo de documento valido.';
        }

        idEl.setCustomValidity( ok ? '' : msg );
        return ok;
    }

	// Bootstrap owner contacts UI behaviors on admin page load.
	$( function () {
		try {
			initOwnerContactDocumentRules();
		} catch ( ownerContactsInitError ) {
			window.console && window.console.error && window.console.error( 'Owner contact rules init failed', ownerContactsInitError );
		}

		try {
			initLegalAgentModal();
		} catch ( legalAgentModalInitError ) {
			window.console && window.console.error && window.console.error( 'Legal agent modal init failed', legalAgentModalInitError );
		}
  } );

	// ── Score guest via AI ──────────────────────────────────────────────────
	$( document ).on( 'click', '.af-score-guest', function () {
		var $btn = $( this );
		var guestId = $btn.data( 'guest-id' );

		$btn.prop( 'disabled', true );

		$.post( afAdmin.ajaxUrl, {
			action: 'af_score_guest',
			nonce: afAdmin.guestNonce,
			guest_id: guestId,
		} )
			.done( function ( response ) {
				if ( response.success ) {
					var score = parseFloat( response.data.score ).toFixed( 2 );
					$btn.closest( 'tr' ).find( 'td:nth-child(6)' ).text( score );
					if ( response.data.summary ) {
						notify( 'Resumen IA: ' + response.data.summary, 'info' );
					}
				} else {
					notify( response.data && response.data.message ? response.data.message : 'Error al calificar al huesped.' );
				}
			} )
			.fail( function () {
				notify( 'La solicitud fallo.' );
			} )
			.always( function () {
				$btn.prop( 'disabled', false );
			} );
	} );

	// ── Create guest from Guests page form ─────────────────────────────────
	$( document ).on( 'click', '#af-new-guest', function () {
		$( '#af-guest-form-card' ).show();
		$( '#af_guest_id_number' ).trigger( 'focus' );
	} );

	$( document ).on( 'click', '#af-cancel-new-guest', function () {
		var formEl = document.getElementById( 'af-guest-form' );
		if ( formEl ) {
			formEl.reset();
		}
		$( '#af-guest-form-card' ).hide();
	} );

	$( document ).on( 'input', '#af_guest_phone', function () {
		$( this ).val( String( $( this ).val() || '' ).replace( /\D+/g, '' ).slice( 0, 10 ) );
	} );

	function afSanitizeIdNumber( $input, type ) {
		var val = String( $input.val() || '' );
		if ( 'pasaporte' === type ) {
			val = val.replace( /[^A-Za-z0-9]/g, '' ).toUpperCase().slice( 0, 12 );
		} else {
			val = val.replace( /\D+/g, '' ).slice( 0, 'ruc' === type ? 13 : 10 );
		}
		$input.val( val );
	}

	$( document ).on( 'input', '#af_guest_id_number', function () {
		afSanitizeIdNumber( $( this ), $( '#af_guest_id_type' ).val() );
	} );

	$( document ).on( 'change', '#af_guest_id_type', function () {
		var type = $( this ).val();
		var hints = {
			cedula: 'Solo números: 10 dígitos para cédula.',
			ruc: 'Solo números: 13 dígitos para RUC.',
			pasaporte: 'Letras y números, de 6 a 12 caracteres.'
		};
		$( '#af_guest_id_hint' ).text( hints[ type ] || '' );
		var $docLabel = $( '#af_guest_cedula_label' );
		$docLabel.text( $docLabel.data( 'pasaporte' ) && 'pasaporte' === type ? $docLabel.data( 'pasaporte' ) : $docLabel.data( 'cedula' ) );
		afSanitizeIdNumber( $( '#af_guest_id_number' ), type );
	} );

	// Vincular inmueble: muestra vigencia/canon/garantía y precarga el canon del inmueble.
	$( document ).on( 'change', '#af_guest_accommodation_id', function () {
		var $opt = $( this ).find( 'option:selected' );
		var linked = !! $( this ).val();
		var $rows = $( '.af-guest-link-field' );

		$rows.prop( 'hidden', ! linked );
		$( '#af_guest_rental_start_date, #af_guest_rental_end_date' ).prop( 'required', linked );
		if ( linked && ! $( '#af_guest_desired_price' ).val() ) {
			$( '#af_guest_desired_price' ).val( $opt.data( 'rent' ) || '' );
		}
	} );

	// Botón de calendario: abre el picker nativo oculto y convierte YYYY-MM-DD → DD/MM/AAAA.
	$( document ).on( 'click', '.af-date-picker-btn', function () {
		var $native = $( this ).next( '.af-date-picker-native' );
		if ( $native.length && $native[0].showPicker ) {
			try { $native[0].showPicker(); } catch ( e ) { /* navegador sin soporte */ }
		}
	} );
	$( document ).on( 'change', '.af-date-picker-native', function () {
		var val    = $( this ).val(); // YYYY-MM-DD
		var target = $( this ).data( 'target' );
		if ( val && target ) {
			var parts = val.split( '-' );
			$( '#' + target ).val( parts[2] + '/' + parts[1] + '/' + parts[0] ).trigger( 'input' );
		}
	} );

	// Máscara DD/MM/AAAA para los campos de fecha del formulario de inquilino.
	$( document ).on( 'input', '#af_guest_rental_start_date, #af_guest_rental_end_date', function () {
		var digits = String( $( this ).val() || '' ).replace( /\D/g, '' ).slice( 0, 8 );
		var formatted = digits;
		if ( digits.length > 4 ) {
			formatted = digits.slice( 0, 2 ) + '/' + digits.slice( 2, 4 ) + '/' + digits.slice( 4 );
		} else if ( digits.length > 2 ) {
			formatted = digits.slice( 0, 2 ) + '/' + digits.slice( 2 );
		}
		$( this ).val( formatted );
	} );

	// Antecedentes penales: solo para nacionalidad extranjera (vacío = no definido, no se pide).
	function afToggleForeignDocs() {
		var nat = String( $( '#af_guest_nationality' ).val() || '' );
		var foreign = '' !== nat && 'ecuatoriana' !== nat.toLowerCase();
		$( '.af-guest-foreign-field' ).prop( 'hidden', ! foreign );
		$( '#af_guest_antecedentes_penales_pdf' ).prop( 'required', foreign );
		if ( ! foreign ) { $( '#af_guest_antecedentes_penales_pdf' ).val( '' ); }
	}
	$( document ).on( 'change', '#af_guest_nationality', afToggleForeignDocs );

	$( document ).on( 'click', '#af-cancel-new-guest', function () {
		$( '.af-guest-link-field' ).prop( 'hidden', true );
		setTimeout( afToggleForeignDocs, 0 );
	} );

	$( document ).on( 'submit', '#af-guest-form', function ( event ) {
		event.preventDefault();

		var formEl = this;
		var $form = $( formEl );
		var $submit = $form.find( 'button[type="submit"]' );
		var formData;

		if ( ! formEl.checkValidity() ) {
			formEl.reportValidity();
			return;
		}

		$submit.prop( 'disabled', true );

		formData = new FormData( formEl );
		formData.set( 'action', 'af_create_guest' );
		formData.set( 'nonce', afAdmin.guestNonce || formData.get( 'nonce' ) || '' );

		// Convertir DD/MM/AAAA → YYYY-MM-DD para el backend.
		[ 'rental_start_date', 'rental_end_date' ].forEach( function ( field ) {
			var raw = String( formData.get( field ) || '' ).trim();
			if ( /^\d{2}\/\d{2}\/\d{4}$/.test( raw ) ) {
				var parts = raw.split( '/' );
				formData.set( field, parts[2] + '-' + parts[1] + '-' + parts[0] );
			}
		} );

		$.ajax( {
			url: afAdmin.ajaxUrl,
			method: 'POST',
			dataType: 'json',
			data: formData,
			processData: false,
			contentType: false,
		} )
			.done( function ( response ) {
				if ( response && response.success ) {
					notify( 'Inquilino registrado correctamente.', 'success' );
					setTimeout( function () { window.location.reload(); }, 1400 );
					return;
				}

				$submit.prop( 'disabled', false );
				notify( response && response.data && response.data.message ? response.data.message : 'No se pudo crear el huesped.' );
			} )
			.fail( function ( jqXHR ) {
				$submit.prop( 'disabled', false );

				var httpStatus = jqXHR.status || 0;
				var rawText    = ( jqXHR.responseText || '' ).substring( 0, 500 );

				if ( window.console && console.error ) {
					console.error( '[AF] af_create_guest falló — HTTP ' + httpStatus + ' — ' + rawText );
				}

				// Intentar extraer el mensaje real del JSON de respuesta antes de
				// mostrar un mensaje genérico. Útil cuando el servidor devuelve 403,
				// 413, 500 con un cuerpo JSON válido.
				var userMsg = 'La solicitud falló (HTTP ' + httpStatus + ').';
				try {
					var parsed = JSON.parse( jqXHR.responseText );
					if ( parsed && parsed.data && parsed.data.message ) {
						userMsg = parsed.data.message + ' (HTTP ' + httpStatus + ')';
					}
				} catch ( e ) {
					// La respuesta no es JSON (PHP fatal, HTML de error, etc.).
					// Mostrar fragmento del body para que el operador pueda orientarse.
					if ( rawText ) {
						userMsg += ' Respuesta del servidor: ' + rawText.replace( /<[^>]+>/g, '' ).substring( 0, 200 );
					}
				}

				notify( userMsg );
			} );
	} );

	// ── Show forms for new entries ──────────────────────────────────────────
	$( document ).on( 'click', '.af-new-entry', function () {
		var $btn = $( this );
		var entryType = $btn.data( 'entry-type' );

		// Example logic to show forms dynamically
		if ( entryType === 'cleaning-request' ) {
			notify( 'Mostrar formulario para nueva solicitud de limpieza', 'info' );
		} else if ( entryType === 'owner-contact' ) {
			notify( 'Mostrar formulario para nuevo contacto de propietario', 'info' );
		} else if ( entryType === 'lease' ) {
			notify( 'Mostrar formulario para nuevo contrato', 'info' );
		} else if ( entryType === 'guest' ) {
			notify( 'Mostrar formulario para nuevo huesped', 'info' );
		} else {
			notify( 'Tipo de registro desconocido.' );
		}
	} );

	// ── Template Preview Handler ─────────────────────────────────────────────
	// Moved to admin-template-analyzer.js. That file (plus mammoth.browser.min.js,
	// 628 KB) is now enqueued only on the owner-contacts / contracts screens.

	// ── SRI Configuration Validation ────────────────────────────────────────────

	// Email validation - show error message if invalid
	$( document ).on( 'change keyup', '#af_email_notificacion', function () {
		var $field = $( this );
		var email = $field.val().trim();
		var $error = $( '#af-email-error' );
		var emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

		if ( email.length > 0 && ! emailRegex.test( email ) ) {
			$error.text( 'Formato de email inválido. Ej: admin@ejemplo.com' ).show();
		} else {
			$error.hide();
		}
	} );

	// RUC Lookup functionality
	$( document ).on( 'click', '#af-ruc-lookup-btn', function ( e ) {
		e.preventDefault();

		var $btn = $( this );
		var $status = $( '#af-ruc-lookup-status' );
		var ruc = $( '#af_ruc' ).val().trim().replace( /\D/g, '' );

		if ( ruc.length !== 13 ) {
			$status.text( '❌ El RUC debe tener 13 dígitos' ).css( 'color', '#d9534f' );
			return;
		}

		$btn.prop( 'disabled', true ).text( '⏳ Consultando...' );
		$status.text( '' ).css( 'color', '#666' );

		$.post( afAdmin.ajaxUrl, {
			action: 'af_sri_ruc_lookup',
			nonce: afAdmin.billingNonce,
			ruc: ruc,
		} )
			.done( function ( response ) {
				if ( response.success && response.data ) {
					$( '#af_razon_social' ).val( response.data.razon_social || '' );
					$( '#af_nombre_comercial' ).val( response.data.nombre_comercial || '' );
					var dirEstab = response.data.dir_establecimiento || '';
					$( '#af_dir_establecimiento' ).val( dirEstab );
					$( '#af_dir_matriz' ).val( dirEstab ).data( 'af-prev-estab', dirEstab.trim() );

					// Set obligado_contabilidad radio button
					if ( response.data.obligado_contabilidad ) {
						$( 'input[name="af_obligado_contabilidad"][value="' + response.data.obligado_contabilidad + '"]' ).prop( 'checked', true );
					}

					$status.text( '✅ Datos cargados desde el SRI' ).css( 'color', '#2f7d73' );
					$( '#af_dir_establecimiento' ).trigger( 'change' ); // Validate address
					afUpdateDirMatrizBadge();
				} else {
					$status.text( '❌ ' + ( response.data ? response.data.message : 'No se pudo consultar el RUC' ) ).css( 'color', '#d9534f' );
				}
			} )
			.fail( function () {
				$status.text( '❌ Error de conexión' ).css( 'color', '#d9534f' );
			} )
			.always( function () {
				$btn.prop( 'disabled', false ).text( '🔍 Consultar en SRI' );
			} );
	} );

	// ─── Auto-fill y badge: Dirección Matriz = Dirección del Establecimiento ─
	function afUpdateDirMatrizBadge() {
		var $estabEl = $( '#af_dir_establecimiento' );
		var $matrizEl = $( '#af_dir_matriz' );
		if ( ! $estabEl.length || ! $matrizEl.length ) {
			return;
		}
		var estab  = $estabEl.val().trim();
		var matriz = $matrizEl.val().trim();
		var $desc  = $( '#af-dir-matriz-desc' );

		if ( $desc.length === 0 ) {
			return;
		}

		if ( estab && estab === matriz ) {
			$desc.html( '<span style="color:#2f7d73; font-weight:500;">✓ Igual a la dirección del establecimiento.</span>' );
		} else {
			$desc.text( 'Opcional. Solo si es diferente a la dirección del establecimiento.' );
		}
	}

	// Cuando el usuario escribe en Dirección del Establecimiento,
	// auto-completar Dirección Matriz si estaba vacía o sincronizada.
	$( document ).on( 'input', '#af_dir_establecimiento', function () {
		var $matriz   = $( '#af_dir_matriz' );
		var prevEstab = $matriz.data( 'af-prev-estab' ) || '';
		var curMatriz = $matriz.val().trim();

		if ( curMatriz === '' || curMatriz === prevEstab ) {
			$matriz.val( $( this ).val() );
		}

		$matriz.data( 'af-prev-estab', $( this ).val().trim() );
		afUpdateDirMatrizBadge();
	} );

	// Cuando el usuario edita Dirección Matriz manualmente, solo actualizar badge.
	$( document ).on( 'input', '#af_dir_matriz', afUpdateDirMatrizBadge );

	// Inicializar al cargar la página (solo en billing-settings).
	if ( $( '#af_dir_establecimiento' ).length ) {
		var $afDirMatrizInit = $( '#af_dir_matriz' );
		var afEstabInit = $( '#af_dir_establecimiento' ).val().trim();
		if ( $afDirMatrizInit.val().trim() === '' && afEstabInit !== '' ) {
			$afDirMatrizInit.val( $( '#af_dir_establecimiento' ).val() );
		}
		$afDirMatrizInit.data( 'af-prev-estab', $( '#af_dir_establecimiento' ).val().trim() );
		afUpdateDirMatrizBadge();
	}

} )( jQuery );

// ── Accommodation Gallery – media picker (no jQuery dependency) ─────────────
( function () {
	'use strict';

	var galleryGrid   = document.getElementById( 'af-gallery-grid' );
	var galleryInput  = document.getElementById( 'af_gallery_ids' );
	var galleryAddBtn = document.getElementById( 'af-gallery-add-btn' );
	var countNum      = document.getElementById( 'af-gallery-count-num' );

	if ( ! galleryGrid || ! galleryInput || ! galleryAddBtn ) {
		return;
	}

	var MAX_PHOTOS = 20;

	function getIds() {
		var val = galleryInput.value.trim();
		if ( ! val ) {
			return [];
		}
		return val.split( ',' ).map( Number ).filter( Boolean );
	}

	function setIds( ids ) {
		galleryInput.value = ids.join( ',' );
		if ( countNum ) {
			countNum.textContent = String( ids.length );
		}
	}

	function removeId( id ) {
		var ids = getIds().filter( function ( i ) { return i !== id; } );
		setIds( ids );
	}

	function renderItem( id, url ) {
		var item = document.createElement( 'div' );
		item.className = 'af-gallery-item';
		item.dataset.id = String( id );

		var img = document.createElement( 'img' );
		img.src = url;
		img.alt = '';

		var btn = document.createElement( 'button' );
		btn.type = 'button';
		btn.className = 'af-gallery-item__remove';
		btn.title = 'Eliminar foto';
		btn.innerHTML = '&#x2715;';
		btn.addEventListener( 'click', function () {
			item.remove();
			removeId( id );
		} );

		item.appendChild( img );
		item.appendChild( btn );
		return item;
	}

	// Bind existing remove buttons
	galleryGrid.querySelectorAll( '.af-gallery-item__remove' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			var item = btn.closest( '.af-gallery-item' );
			var id   = parseInt( item.dataset.id, 10 );
			item.remove();
			removeId( id );
		} );
	} );

	// Open media frame
	galleryAddBtn.addEventListener( 'click', function () {
		if ( typeof wp === 'undefined' || ! wp.media ) {
			return;
		}

		var currentIds = getIds();
		if ( currentIds.length >= MAX_PHOTOS ) {
			// eslint-disable-next-line no-alert
			notify( 'Máximo ' + MAX_PHOTOS + ' fotos permitidas.' );
			return;
		}

		var frame = wp.media( {
			title: 'Seleccionar fotos del inmueble',
			button: { text: 'Agregar fotos seleccionadas' },
			multiple: 'add',
			library: { type: 'image' },
		} );

		frame.on( 'select', function () {
			var selection = frame.state().get( 'selection' );
			var ids = getIds();

			selection.each( function ( attachment ) {
				var id  = attachment.id;
				var url = attachment.attributes.sizes && attachment.attributes.sizes.thumbnail
					? attachment.attributes.sizes.thumbnail.url
					: attachment.attributes.url;

				if ( ids.indexOf( id ) === -1 && ids.length < MAX_PHOTOS ) {
					ids.push( id );
					galleryGrid.appendChild( renderItem( id, url ) );
				}
			} );

			setIds( ids );
		} );

		frame.open();
	} );
} )();
