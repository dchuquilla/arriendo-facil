<?php
/**
 * Public shared catalog template (https://site.tld/catalogo/<token>/).
 *
 * Renders the exact same dataset that backs the PDF download, grouped by
 * building, with client-side filters and flip cards for the full details.
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

global $af_catalog_share_user, $af_catalog_share_not_found;

$catalog_share_user      = isset( $GLOBALS['af_catalog_share_user'] ) ? $GLOBALS['af_catalog_share_user'] : null;
$catalog_share_not_found = (bool) ( isset( $GLOBALS['af_catalog_share_not_found'] ) ? $GLOBALS['af_catalog_share_not_found'] : false );
$catalog_share_token     = isset( $GLOBALS['af_catalog_share_token'] ) ? $GLOBALS['af_catalog_share_token'] : '';

$catalog = array(
	'company'   => '',
	'email'     => '',
	'phone'     => '',
	'whatsapp'  => '',
	'groups'    => array(),
	'total'     => 0,
	'available' => 0,
);

if ( $catalog_share_user instanceof WP_User ) {
	$catalog_post = isset( $GLOBALS['af_catalog_share_catalog'] ) ? $GLOBALS['af_catalog_share_catalog'] : null;
	$catalog      = Arriendo_Facil_Catalog_Share::get_catalog(
		$catalog_share_user,
		$catalog_post ? Arriendo_Facil_Catalogs::property_ids( $catalog_post->ID ) : null
	);
}

$catalog_share_company = $catalog['company'];
$catalog_share_groups  = $catalog['groups'];
$catalog_share_total   = (int) $catalog['total'];
$catalog_share_free    = (int) $catalog['available'];

/*
 * Single-property mode (?inmueble=<id>): the same catalog narrowed to one
 * card. Filtering the already owner-scoped dataset means an ID that belongs
 * to someone else, or is hidden/inactive, simply never matches.
 */
$af_single_id     = isset( $_GET[ Arriendo_Facil_Catalog_Share::PROPERTY_ARG ] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	? absint( wp_unslash( $_GET[ Arriendo_Facil_Catalog_Share::PROPERTY_ARG ] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	: 0;
$af_single_mode   = false;
$af_single_missing = false;

if ( $af_single_id && ! $catalog_share_not_found ) {
	$af_filtered = array();

	foreach ( $catalog_share_groups as $af_group ) {
		$af_cards = array_values(
			array_filter(
				$af_group['cards'],
				static function ( $c ) use ( $af_single_id ) {
					return (int) $c['id'] === $af_single_id;
				}
			)
		);

		if ( $af_cards ) {
			$af_group['cards'] = $af_cards;
			$af_filtered[]     = $af_group;
		}
	}

	if ( $af_filtered ) {
		$af_single_mode        = true;
		$catalog_share_groups  = $af_filtered;
		$catalog_share_total   = 1;
		$catalog_share_free    = ( 'available' === $af_filtered[0]['cards'][0]['status'] ) ? 1 : 0;
	} else {
		$af_single_missing = true;
	}
}

/*
 * Filter vocabulary, collected from the rendered cards so the controls can
 * never offer a value that returns zero results.
 */
$af_filter_statuses = array();
$af_filter_types    = array();

foreach ( $catalog_share_groups as $af_group ) {
	foreach ( $af_group['cards'] as $af_card ) {
		if ( ! empty( $af_card['type'] ) ) {
			$af_filter_types[ $af_card['type'] ] = true;
		}
		if ( ! empty( $af_card['status_lbl'] ) ) {
			$af_filter_statuses[ $af_card['status_lbl'] ] = true;
		}
	}
}

$af_filter_statuses = array_keys( $af_filter_statuses );
$af_filter_types    = array_keys( $af_filter_types );

sort( $af_filter_statuses );
sort( $af_filter_types );

$af_pdf_url = $catalog_share_token
	? add_query_arg( Arriendo_Facil_Catalog_Share::PDF_ARG, '1', home_url( '/' . Arriendo_Facil_Catalog_Share::REWRITE_SLUG . '/' . $catalog_share_token . '/' ) )
	: '';

get_header();
?>

<main class="af-cs-page">

	<header class="af-cs-hero">
		<div class="af-cs-hero__inner">
			<p class="af-cs-hero__eyebrow"><?php esc_html_e( 'Catálogo de inmuebles', 'arriendo-facil' ); ?></p>
			<h1 class="af-cs-hero__title"><?php echo esc_html( $catalog_share_company ); ?></h1>

			<p class="af-cs-hero__subtitle">
				<?php
				if ( $catalog_share_not_found ) {
					esc_html_e( 'Este catálogo ya no está disponible o el enlace es incorrecto.', 'arriendo-facil' );
				} else {
					echo esc_html(
						sprintf(
							/* translators: 1: total properties, 2: available properties */
							_n(
								'%1$d inmueble · %2$d disponible',
								'%1$d inmuebles · %2$d disponibles',
								$catalog_share_total,
								'arriendo-facil'
							),
							$catalog_share_total,
							$catalog_share_free
						)
					);
				}
				?>
			</p>

			<?php if ( $catalog['phone'] || $catalog['email'] ) : ?>
				<ul class="af-cs-hero__contact">
					<?php if ( $catalog['phone'] ) : ?>
						<li>
							<a href="tel:<?php echo esc_attr( preg_replace( '/[^0-9+]/', '', $catalog['phone'] ) ); ?>">
								<?php echo esc_html( $catalog['phone'] ); ?>
							</a>
						</li>
					<?php endif; ?>
					<?php if ( $catalog['email'] ) : ?>
						<li>
							<a href="mailto:<?php echo esc_attr( $catalog['email'] ); ?>">
								<?php echo esc_html( $catalog['email'] ); ?>
							</a>
						</li>
					<?php endif; ?>
				</ul>
			<?php endif; ?>
		</div>

		<?php if ( ! $af_single_mode && ! $catalog_share_not_found && $catalog_share_total > 0 ) : ?>
			<div class="af-cs-toolbar">
				<?php if ( $af_pdf_url ) : ?>
					<a class="af-cs-btn af-cs-btn--primary" href="<?php echo esc_url( $af_pdf_url ); ?>">
						<?php esc_html_e( 'Descargar PDF', 'arriendo-facil' ); ?>
					</a>
				<?php endif; ?>
				<button type="button" class="af-cs-btn af-cs-btn--ghost af-cs-print">
					<?php esc_html_e( 'Imprimir', 'arriendo-facil' ); ?>
				</button>
			</div>
		<?php endif; ?>
	</header>

	<?php if ( $catalog_share_not_found ) : ?>

		<div class="af-cs-empty">
			<p><?php esc_html_e( 'Pide a tu gestor de propiedades un enlace actualizado para ver el catálogo.', 'arriendo-facil' ); ?></p>
		</div>

	<?php elseif ( empty( $catalog_share_groups ) ) : ?>

		<div class="af-cs-empty">
			<p><?php esc_html_e( 'Aún no hay propiedades publicadas en este catálogo.', 'arriendo-facil' ); ?></p>
		</div>

	<?php else : ?>

		<?php if ( $af_single_missing ) : ?>
			<div class="af-cs-noresults">
				<p><?php esc_html_e( 'El inmueble solicitado ya no está disponible. Te mostramos el resto del catálogo.', 'arriendo-facil' ); ?></p>
			</div>
		<?php endif; ?>

		<?php if ( ! $af_single_mode ) : ?>
		<div class="af-cs-filters" role="search">
			<div class="af-cs-filters__field af-cs-filters__field--search">
				<label class="screen-reader-text" for="af-cs-q"><?php esc_html_e( 'Buscar', 'arriendo-facil' ); ?></label>
				<input
					type="search"
					id="af-cs-q"
					class="af-cs-filters__input"
					placeholder="<?php esc_attr_e( 'Buscar por nombre o dirección…', 'arriendo-facil' ); ?>"
					autocomplete="off"
				/>
			</div>

			<?php if ( count( $af_filter_statuses ) > 1 ) : ?>
				<div class="af-cs-filters__field">
					<label class="screen-reader-text" for="af-cs-status"><?php esc_html_e( 'Estado', 'arriendo-facil' ); ?></label>
					<select id="af-cs-status" class="af-cs-filters__input">
						<option value=""><?php esc_html_e( 'Todos los estados', 'arriendo-facil' ); ?></option>
						<?php foreach ( $af_filter_statuses as $af_status_label ) : ?>
							<option value="<?php echo esc_attr( $af_status_label ); ?>"><?php echo esc_html( $af_status_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			<?php endif; ?>

			<?php if ( count( $af_filter_types ) > 1 ) : ?>
				<div class="af-cs-filters__field">
					<label class="screen-reader-text" for="af-cs-type"><?php esc_html_e( 'Tipo', 'arriendo-facil' ); ?></label>
					<select id="af-cs-type" class="af-cs-filters__input">
						<option value=""><?php esc_html_e( 'Todos los tipos', 'arriendo-facil' ); ?></option>
						<?php foreach ( $af_filter_types as $af_type_label ) : ?>
							<option value="<?php echo esc_attr( $af_type_label ); ?>"><?php echo esc_html( $af_type_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			<?php endif; ?>

			<div class="af-cs-filters__field">
				<label class="screen-reader-text" for="af-cs-beds"><?php esc_html_e( 'Dormitorios', 'arriendo-facil' ); ?></label>
				<select id="af-cs-beds" class="af-cs-filters__input">
					<option value=""><?php esc_html_e( 'Dormitorios: todos', 'arriendo-facil' ); ?></option>
					<option value="1">1+</option>
					<option value="2">2+</option>
					<option value="3">3+</option>
					<option value="4">4+</option>
				</select>
			</div>
		</div>

		<?php endif; ?>

		<p class="af-cs-count" data-af-cs-count hidden></p>

		<div class="af-cs-noresults" data-af-cs-empty hidden>
			<p><?php esc_html_e( 'Ninguna propiedad coincide con el filtro.', 'arriendo-facil' ); ?></p>
		</div>

		<?php foreach ( $catalog_share_groups as $af_group ) : ?>
			<section
				class="af-cs-group"
				data-af-cs-group
				data-af-cs-group-name="<?php echo esc_attr( $af_group['name'] ); ?>"
			>
				<div class="af-cs-group__head">
					<?php if ( $af_single_mode ) : ?>
						<?php
						// The "loose" bucket name only makes sense next to other groups.
						$af_single_heading = (int) $af_group['id']
							? $af_group['name']
							: __( 'Detalles del inmueble', 'arriendo-facil' );
						?>
						<h2 class="af-cs-group__title"><?php echo esc_html( $af_single_heading ); ?></h2>
					<?php else : ?>
					<h2 class="af-cs-group__title"><?php echo esc_html( $af_group['name'] ); ?></h2>
					<span class="af-cs-group__count" data-af-cs-group-count>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: number of properties */
								_n( '%d inmueble', '%d inmuebles', count( $af_group['cards'] ), 'arriendo-facil' ),
								count( $af_group['cards'] )
							)
						);
						?>
					</span>
					<?php endif; ?>
				</div>

				<div class="af-cs-grid">
					<?php foreach ( $af_group['cards'] as $af_card ) : ?>
						<?php
						/*
						 * The searchable haystack is rendered once and reused by
						 * the filter script, so there is a single source of truth
						 * for what "matches".
						 */
						$af_haystack = strtolower(
							$af_card['title'] . ' ' .
							$af_card['address'] . ' ' .
							$af_card['type'] . ' ' .
							$af_card['status_lbl'] . ' ' .
							$af_group['name'] . ' ' .
							implode( ' ', (array) $af_card['amenities'] )
						);

						/*
						 * "Me interesa" ya no escribe directo al gestor: lleva a su
						 * pre-registro (con este inmueble preseleccionado) y, al
						 * terminar, ese formulario abre WhatsApp con el mensaje listo.
						 */
						$af_ws_message = ( $catalog_share_user instanceof WP_User )
							? Arriendo_Facil_Tenant_Prereg::url( (int) $catalog_share_user->ID, (int) $af_card['id'], 'catalogo' )
							: '';

						/*
						 * Label/value pairs for the back of the card, in the
						 * order a prospect reads them. Built here so the
						 * template only has to loop, never to branch.
						 */
						$af_facts = array();

						if ( $af_card['address'] ) {
							$af_facts[ __( 'Ubicación', 'arriendo-facil' ) ] = $af_card['address'];
						}
						if ( $af_card['floor'] ) {
							$af_facts[ __( 'Piso', 'arriendo-facil' ) ] = sprintf(
								/* translators: %d: floor number */
								__( '%d', 'arriendo-facil' ),
								$af_card['floor']
							);
						}
						if ( $af_card['year_built'] ) {
							$af_facts[ __( 'Año', 'arriendo-facil' ) ] = sprintf(
								/* translators: %d: year of construction */
								__( '%d', 'arriendo-facil' ),
								$af_card['year_built']
							);
						}
						if ( ! empty( $af_card['furnished'] ) ) {
							$af_facts[ __( 'Amoblamiento', 'arriendo-facil' ) ] = $af_card['furnished'];
						}
						if ( ! empty( $af_card['condition'] ) ) {
							$af_facts[ __( 'Conservación', 'arriendo-facil' ) ] = $af_card['condition'];
						}

						$af_photos = ! empty( $af_card['photos'] ) ? (array) $af_card['photos'] : ( $af_card['thumb'] ? array( $af_card['thumb'] ) : array() );

						/* All modal data encoded once here, read by JS on "Ver detalles" click. */
						$af_modal_data = array(
							'title'         => $af_card['title'],
							'type'          => $af_card['type'],
							'status'        => $af_card['status'],
							'status_lbl'    => $af_card['status_lbl'],
							'price'         => $af_card['monthly_rent'] > 0 ? number_format_i18n( $af_card['monthly_rent'], 2 ) : '',
							'address'       => $af_card['address'],
							'photos'        => $af_photos,
							'excerpt'       => $af_card['excerpt'],
							'bedrooms'      => $af_card['bedrooms'],
							'bathrooms'     => $af_card['bathrooms'],
							'square_meters' => $af_card['square_meters'],
							'parking'       => $af_card['parking'],
							'floor'         => $af_card['floor'],
							'year_built'    => $af_card['year_built'],
							'furnished'     => $af_card['furnished'],
							'condition'     => $af_card['condition'],
							'amenities'     => array_values( (array) $af_card['amenities'] ),
							'utilities'     => array_values( (array) $af_card['utilities'] ),
							'whatsapp'      => $af_ws_message,
							'facts'         => $af_facts,
						);
						?>
						<article
							class="af-cs-card"
							data-af-cs-card
							data-af-cs-search="<?php echo esc_attr( $af_haystack ); ?>"
							data-af-cs-status="<?php echo esc_attr( $af_card['status_lbl'] ); ?>"
							data-af-cs-type="<?php echo esc_attr( $af_card['type'] ); ?>"
							data-af-cs-beds="<?php echo esc_attr( (int) $af_card['bedrooms'] ); ?>"
							data-af-cs-detail="<?php echo esc_attr( wp_json_encode( $af_modal_data ) ); ?>"
						>
							<div class="af-cs-card__media">
								<?php if ( $af_photos ) : ?>
									<img
										class="af-cs-card__thumb"
										src="<?php echo esc_url( $af_photos[0] ); ?>"
										alt="<?php echo esc_attr( $af_card['title'] ); ?>"
										loading="lazy"
									/>
									<?php if ( count( $af_photos ) > 1 ) : ?>
										<span class="af-cs-card__photo-count" aria-hidden="true">
											<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/></svg>
											<?php echo esc_html( count( $af_photos ) ); ?>
										</span>
									<?php endif; ?>
								<?php else : ?>
									<div class="af-cs-card__placeholder" aria-hidden="true">
										<svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9,22 9,12 15,12 15,22"/></svg>
									</div>
								<?php endif; ?>
								<span class="af-cs-card__badge af-cs-card__badge--<?php echo esc_attr( $af_card['status'] ); ?>">
									<?php echo esc_html( $af_card['status_lbl'] ); ?>
								</span>
							</div>

							<div class="af-cs-card__body">
								<?php if ( $af_card['type'] ) : ?>
									<span class="af-cs-card__type"><?php echo esc_html( $af_card['type'] ); ?></span>
								<?php endif; ?>
								<h3 class="af-cs-card__title"><?php echo esc_html( $af_card['title'] ); ?></h3>
								<?php if ( $af_card['address'] ) : ?>
									<p class="af-cs-card__address">
										<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
										<?php echo esc_html( $af_card['address'] ); ?>
									</p>
								<?php endif; ?>

								<ul class="af-cs-card__specs">
									<?php if ( $af_card['bedrooms'] ) : ?>
										<li>
											<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M2 20v-8a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v8"/><path d="M4 10V6a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v4"/><path d="M12 10v10"/><path d="M2 15h20"/></svg>
											<?php echo esc_html( $af_card['bedrooms'] ); ?>
										</li>
									<?php endif; ?>
									<?php if ( $af_card['bathrooms'] ) : ?>
										<li>
											<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M9 6 6.5 3.5a1.5 1.5 0 0 0-1-.5C4.683 3 4 3.683 4 4.5V17a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-5"/><line x1="10" y1="5" x2="8" y2="7"/><line x1="2" y1="12" x2="22" y2="12"/></svg>
											<?php echo esc_html( $af_card['bathrooms'] ); ?>
										</li>
									<?php endif; ?>
									<?php if ( $af_card['square_meters'] > 0 ) : ?>
										<li>
											<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/></svg>
											<?php echo esc_html( number_format_i18n( $af_card['square_meters'] ) ); ?> m²
										</li>
									<?php endif; ?>
									<?php if ( $af_card['parking'] > 0 ) : ?>
										<li>
											<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="2" y="6" width="20" height="14" rx="2"/><path d="M2 10h20"/><path d="M7 15h.01M12 15h.01M17 15h.01"/></svg>
											<?php echo esc_html( $af_card['parking'] ); ?>
										</li>
									<?php endif; ?>
								</ul>
							</div>

							<div class="af-cs-card__footer">
								<div class="af-cs-card__price">
									<?php if ( $af_card['monthly_rent'] > 0 ) : ?>
										<strong>$<?php echo esc_html( number_format_i18n( $af_card['monthly_rent'], 2 ) ); ?></strong>
										<small><?php esc_html_e( '/ mes', 'arriendo-facil' ); ?></small>
									<?php else : ?>
										<strong class="af-cs-card__price--na"><?php esc_html_e( 'A consultar', 'arriendo-facil' ); ?></strong>
									<?php endif; ?>
								</div>
								<button
									type="button"
									class="af-cs-btn af-cs-btn--detail"
									data-af-cs-open
									aria-haspopup="dialog"
								>
									<?php esc_html_e( 'Ver detalles', 'arriendo-facil' ); ?>
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
								</button>
							</div>
						</article>
					<?php endforeach; ?>
				</div>
			</section>
		<?php endforeach; ?>

	<?php endif; ?>

	<!-- Property detail modal — populated via JS from data-af-cs-detail on each card -->
	<div id="af-cs-modal" class="af-cs-modal" role="dialog" aria-modal="true" aria-labelledby="af-cs-modal-title" hidden>
		<div class="af-cs-modal__overlay" data-af-cs-modal-close></div>
		<div class="af-cs-modal__panel">

			<div class="af-cs-modal__gallery" data-af-cs-modal-gallery>
				<button type="button" class="af-cs-modal__close" data-af-cs-modal-close aria-label="<?php esc_attr_e( 'Cerrar', 'arriendo-facil' ); ?>">
					<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
				</button>
				<div class="af-cs-modal__gallery-track" data-af-cs-modal-track></div>
				<button type="button" class="af-cs-modal__gallery-nav af-cs-modal__gallery-nav--prev" data-af-cs-modal-prev aria-label="<?php esc_attr_e( 'Foto anterior', 'arriendo-facil' ); ?>">
					<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15,18 9,12 15,6"/></svg>
				</button>
				<button type="button" class="af-cs-modal__gallery-nav af-cs-modal__gallery-nav--next" data-af-cs-modal-next aria-label="<?php esc_attr_e( 'Foto siguiente', 'arriendo-facil' ); ?>">
					<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9,18 15,12 9,6"/></svg>
				</button>
				<div class="af-cs-modal__gallery-dots" data-af-cs-modal-dots aria-hidden="true"></div>
				<span class="af-cs-modal__gallery-counter" data-af-cs-modal-counter aria-hidden="true"></span>
			</div>

			<div class="af-cs-modal__content">
				<div class="af-cs-modal__header">
					<span class="af-cs-modal__eyebrow" data-af-cs-modal-type></span>
					<h2 class="af-cs-modal__title" id="af-cs-modal-title" data-af-cs-modal-title></h2>
					<p class="af-cs-modal__address" data-af-cs-modal-address></p>
					<div class="af-cs-modal__header-bottom">
						<span class="af-cs-modal__badge" data-af-cs-modal-status></span>
						<p class="af-cs-modal__price" data-af-cs-modal-price></p>
					</div>
				</div>

				<div class="af-cs-modal__body">
					<ul class="af-cs-modal__specs" data-af-cs-modal-specs></ul>

					<div class="af-cs-modal__description" data-af-cs-modal-description></div>

					<dl class="af-cs-modal__facts" data-af-cs-modal-facts></dl>

					<div class="af-cs-modal__chips-section" data-af-cs-modal-amenities-wrap>
						<h3 class="af-cs-modal__section-title"><?php esc_html_e( 'Amenidades', 'arriendo-facil' ); ?></h3>
						<ul class="af-cs-modal__chips" data-af-cs-modal-amenities></ul>
					</div>

					<div class="af-cs-modal__chips-section" data-af-cs-modal-utilities-wrap>
						<h3 class="af-cs-modal__section-title"><?php esc_html_e( 'Servicios incluidos', 'arriendo-facil' ); ?></h3>
						<ul class="af-cs-modal__chips af-cs-modal__chips--util" data-af-cs-modal-utilities></ul>
					</div>

				<div class="af-cs-modal__map-section" data-af-cs-modal-map-wrap>
					<h3 class="af-cs-modal__section-title"><?php esc_html_e( 'Ubicación', 'arriendo-facil' ); ?></h3>
					<div class="af-cs-modal__map-card">
						<div class="af-cs-modal__map-bg" aria-hidden="true">
							<svg class="af-cs-modal__map-grid" width="100%" height="100%" xmlns="http://www.w3.org/2000/svg"><defs><pattern id="af-map-grid" width="32" height="32" patternUnits="userSpaceOnUse"><path d="M 32 0 L 0 0 0 32" fill="none" stroke="rgba(255,255,255,.12)" stroke-width="1"/></pattern></defs><rect width="100%" height="100%" fill="url(#af-map-grid)"/></svg>
						</div>
						<div class="af-cs-modal__map-pin" aria-hidden="true">
							<svg width="36" height="44" viewBox="0 0 36 44" fill="none"><path d="M18 0C8.059 0 0 8.059 0 18c0 13.5 18 26 18 26S36 31.5 36 18C36 8.059 27.941 0 18 0z" fill="#164a55"/><circle cx="18" cy="18" r="8" fill="#fff"/></svg>
						</div>
						<p class="af-cs-modal__map-addr-text" data-af-cs-modal-map-addr></p>
					</div>
					<a class="af-cs-btn af-cs-btn--map-full" data-af-cs-modal-map-link href="#" target="_blank" rel="noopener noreferrer">
						<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
						<?php esc_html_e( 'Abrir ubicación en Google Maps', 'arriendo-facil' ); ?>
					</a>
				</div>

				<div class="af-cs-modal__actions">
						<a class="af-cs-btn af-cs-btn--whatsapp" data-af-cs-modal-whatsapp href="#" target="_blank" rel="noopener noreferrer" hidden>
							<svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 0 1-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 0 1-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 0 1 2.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0 0 12.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 0 0 5.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 0 0-3.48-8.413Z"/></svg>
							<?php esc_html_e( 'Contactar por WhatsApp', 'arriendo-facil' ); ?>
						</a>
					</div>

				</div><!-- /.af-cs-modal__body -->
			</div><!-- /.af-cs-modal__content -->
		</div>
	</div>

</main>

<?php
get_footer();
