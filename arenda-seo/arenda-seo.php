<?php
/**
 * Plugin Name: Arenda SEO
 * Description: SEO для сайта аренды: title/description, Open Graph, микроразметка LocalBusiness/Service/BreadcrumbList, блок перелинковки «Другие услуги», Sitemap в robots.txt, проверка «запрета индексации».
 * Version:     1.0.0
 * Requires PHP: 7.4
 * License:     GPL-2.0-or-later
 * Text Domain: arenda-seo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Arenda_SEO {

	const OPT = 'arenda_seo';

	/** Типы записей, для которых работают мета-поля и перелинковка. */
	private static function post_types() {
		$types = array( 'page', 'post' );
		if ( post_type_exists( 'product' ) ) {
			$types[] = 'product'; // WooCommerce.
		}
		return apply_filters( 'arenda_seo_post_types', $types );
	}

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'save_post', array( __CLASS__, 'save_meta' ), 10, 2 );

		// Заголовок, description и Open Graph выводим только если нет другого SEO-плагина,
		// иначе будут дубли тегов (это хуже, чем их отсутствие).
		if ( ! self::other_seo_plugin() ) {
			add_filter( 'pre_get_document_title', array( __CLASS__, 'document_title' ), 20 );
			add_action( 'wp_head', array( __CLASS__, 'head_meta' ), 1 );
		}
		add_action( 'wp_head', array( __CLASS__, 'head_schema' ), 5 );
		add_filter( 'the_content', array( __CLASS__, 'append_related' ), 20 );
		add_shortcode( 'arenda_services', array( __CLASS__, 'shortcode_services' ) );
		add_filter( 'robots_txt', array( __CLASS__, 'robots_txt' ), 20, 2 );
	}

	/* ------------------------------------------------------------------ */
	/* Утилиты                                                             */
	/* ------------------------------------------------------------------ */

	public static function opt( $key, $default = '' ) {
		$o = get_option( self::OPT, array() );
		return ( isset( $o[ $key ] ) && '' !== $o[ $key ] ) ? $o[ $key ] : $default;
	}

	public static function other_seo_plugin() {
		return defined( 'WPSEO_VERSION' )          // Yoast.
			|| class_exists( 'RankMath' )          // Rank Math.
			|| defined( 'AIOSEO_VERSION' )         // All in One SEO.
			|| defined( 'SEOPRESS_VERSION' )       // SEOPress.
			|| defined( 'THE_SEO_FRAMEWORK_VERSION' );
	}

	private static function current_id() {
		return is_singular() ? (int) get_queried_object_id() : 0;
	}

	private static function replace_vars( $tpl, $post_id ) {
		// Нет цены — убираем кусок шаблона с ней («— от %price% ₽»), чтобы не было «от  ₽».
		if ( false !== strpos( $tpl, '%price%' ) && ( ! $post_id || '' === get_post_meta( $post_id, '_aseo_price', true ) ) ) {
			$tpl = preg_replace( '/\s*[—–-]?\s*[^|—–%]*?%price%[^|—–%]*?(?=\s*(?:\||—|–|\.|$))/u', '', $tpl );
		}
		return strtr(
			$tpl,
			array(
				'%title%' => $post_id ? get_the_title( $post_id ) : get_bloginfo( 'name' ),
				'%city%'  => self::opt( 'city_prep', self::opt( 'city' ) ),
				'%name%'  => self::opt( 'name', get_bloginfo( 'name' ) ),
				'%phone%' => self::opt( 'phone' ),
				'%price%' => $post_id ? get_post_meta( $post_id, '_aseo_price', true ) : '',
			)
		);
	}

	private static function description( $post_id ) {
		if ( $post_id ) {
			$d = get_post_meta( $post_id, '_aseo_desc', true );
			if ( $d ) {
				return self::replace_vars( $d, $post_id );
			}
			$tpl = self::opt( 'desc_tpl' );
			if ( $tpl ) {
				return self::replace_vars( $tpl, $post_id );
			}
			$post = get_post( $post_id );
			$text = $post->post_excerpt ? $post->post_excerpt : $post->post_content;
			return wp_trim_words( wp_strip_all_tags( strip_shortcodes( $text ) ), 28, '…' );
		}
		if ( is_front_page() || is_home() ) {
			return self::opt( 'home_desc', get_bloginfo( 'description' ) );
		}
		return '';
	}

	/* ------------------------------------------------------------------ */
	/* <title>, description, Open Graph                                    */
	/* ------------------------------------------------------------------ */

	public static function document_title( $title ) {
		if ( is_front_page() && self::opt( 'home_title' ) ) {
			return self::opt( 'home_title' );
		}
		$id = self::current_id();
		if ( ! $id ) {
			return $title;
		}
		$custom = get_post_meta( $id, '_aseo_title', true );
		if ( $custom ) {
			return self::replace_vars( $custom, $id );
		}
		$tpl = self::opt( 'title_tpl' );
		return $tpl ? self::replace_vars( $tpl, $id ) : $title;
	}

	public static function head_meta() {
		$id   = self::current_id();
		$desc = self::description( $id );
		if ( $desc ) {
			printf( "<meta name=\"description\" content=\"%s\" />\n", esc_attr( $desc ) );
		}

		$url   = $id ? get_permalink( $id ) : home_url( '/' );
		$title = wp_get_document_title();
		$img   = $id ? get_the_post_thumbnail_url( $id, 'large' ) : '';
		if ( ! $img ) {
			$img = self::opt( 'default_image' );
		}

		echo "<meta property=\"og:locale\" content=\"ru_RU\" />\n";
		echo '<meta property="og:type" content="' . ( $id && ! is_front_page() ? 'article' : 'website' ) . "\" />\n";
		printf( "<meta property=\"og:title\" content=\"%s\" />\n", esc_attr( $title ) );
		if ( $desc ) {
			printf( "<meta property=\"og:description\" content=\"%s\" />\n", esc_attr( $desc ) );
		}
		printf( "<meta property=\"og:url\" content=\"%s\" />\n", esc_url( $url ) );
		printf( "<meta property=\"og:site_name\" content=\"%s\" />\n", esc_attr( self::opt( 'name', get_bloginfo( 'name' ) ) ) );
		if ( $img ) {
			printf( "<meta property=\"og:image\" content=\"%s\" />\n", esc_url( $img ) );
		}
		echo "<meta name=\"twitter:card\" content=\"summary_large_image\" />\n";
	}

	/* ------------------------------------------------------------------ */
	/* Микроразметка Schema.org (JSON-LD)                                  */
	/* ------------------------------------------------------------------ */

	private static function business_node() {
		$node = array(
			'@type'      => self::opt( 'business_type', 'LocalBusiness' ),
			'@id'        => home_url( '/#business' ),
			'name'       => self::opt( 'name', get_bloginfo( 'name' ) ),
			'url'        => home_url( '/' ),
			'telephone'  => self::opt( 'phone' ),
			'priceRange' => self::opt( 'price_range' ),
			'areaServed' => self::opt( 'area', self::opt( 'city' ) ),
			'address'    => array_filter(
				array(
					'@type'           => 'PostalAddress',
					'streetAddress'   => self::opt( 'street' ),
					'addressLocality' => self::opt( 'city' ),
					'addressRegion'   => self::opt( 'region' ),
					'addressCountry'  => self::opt( 'country', 'RU' ),
				)
			),
		);
		$img = self::opt( 'default_image' );
		if ( $img ) {
			$node['image'] = $img;
		}
		if ( self::opt( 'lat' ) && self::opt( 'lng' ) ) {
			$node['geo'] = array(
				'@type'     => 'GeoCoordinates',
				'latitude'  => (float) self::opt( 'lat' ),
				'longitude' => (float) self::opt( 'lng' ),
			);
		}
		if ( self::opt( 'hours' ) ) {
			$node['openingHours'] = self::opt( 'hours' ); // например «Mo-Su 09:00-21:00».
		}
		return array_filter( $node );
	}

	public static function head_schema() {
		$graph = array( self::business_node() );
		$id    = self::current_id();

		// Разметку «Услуга» ставим только на страницы из списка услуг и на товары,
		// а не на «Контакты» или записи блога — неверная разметка вредит.
		$is_service = $id && ! is_front_page()
			&& ( in_array( $id, self::service_ids(), true ) || 'product' === get_post_type( $id ) );

		if ( $id && ! is_front_page() && in_array( get_post_type( $id ), self::post_types(), true ) && ! $is_service ) {
			$graph[] = self::breadcrumbs( $id );
		}

		if ( $is_service ) {
			$service = array(
				'@type'       => 'Service',
				'@id'         => get_permalink( $id ) . '#service',
				'name'        => get_the_title( $id ),
				'description' => self::description( $id ),
				'url'         => get_permalink( $id ),
				'provider'    => array( '@id' => home_url( '/#business' ) ),
				'areaServed'  => self::opt( 'area', self::opt( 'city' ) ),
			);
			$img = get_the_post_thumbnail_url( $id, 'large' );
			if ( $img ) {
				$service['image'] = $img;
			}
			$price = get_post_meta( $id, '_aseo_price', true );
			if ( '' !== $price && is_numeric( str_replace( array( ' ', ',' ), array( '', '.' ), $price ) ) ) {
				$service['offers'] = array(
					'@type'         => 'Offer',
					'price'         => (float) str_replace( array( ' ', ',' ), array( '', '.' ), $price ),
					'priceCurrency' => self::opt( 'currency', 'RUB' ),
					'availability'  => 'https://schema.org/InStock',
				);
			}
			// WooCommerce сам выводит Product-разметку на товарах — Service не дублирует её, а дополняет.
			$graph[] = array_filter( $service );
			$graph[] = self::breadcrumbs( $id );
		}

		$data = array(
			'@context' => 'https://schema.org',
			'@graph'   => $graph,
		);
		echo "<script type=\"application/ld+json\">" . wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ) . "</script>\n";
	}

	private static function breadcrumbs( $id ) {
		$items   = array( array( 'Главная', home_url( '/' ) ) );
		$parents = array_reverse( get_post_ancestors( $id ) );
		foreach ( $parents as $p ) {
			$items[] = array( get_the_title( $p ), get_permalink( $p ) );
		}
		if ( 'product' === get_post_type( $id ) && function_exists( 'wc_get_page_id' ) ) {
			$shop = wc_get_page_id( 'shop' );
			if ( $shop > 0 ) {
				$items[] = array( get_the_title( $shop ), get_permalink( $shop ) );
			}
		}
		$items[] = array( get_the_title( $id ), get_permalink( $id ) );

		$list = array();
		foreach ( $items as $i => $it ) {
			$list[] = array(
				'@type'    => 'ListItem',
				'position' => $i + 1,
				'name'     => wp_strip_all_tags( $it[0] ),
				'item'     => $it[1],
			);
		}
		return array(
			'@type'           => 'BreadcrumbList',
			'itemListElement' => $list,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Перелинковка «Другие услуги»                                        */
	/* ------------------------------------------------------------------ */

	/** ID страниц-услуг из настроек (в заданном порядке). */
	private static function service_ids() {
		$raw = self::opt( 'service_ids' );
		$ids = array_filter( array_map( 'absint', preg_split( '/[\s,;]+/', (string) $raw ) ) );
		return array_values( array_filter( $ids, function ( $i ) {
			return 'publish' === get_post_status( $i );
		} ) );
	}

	private static function related_ids( $current ) {
		$ids = self::service_ids();
		if ( ! $ids && 'product' === get_post_type( $current ) && function_exists( 'wc_get_related_products' ) ) {
			$ids = wc_get_related_products( $current, 6 );
		}
		// Без списка услуг ссылки на страницы не ставим: иначе в «Другие услуги» попадут
		// «Контакты», «Политика конфиденциальности» и т.п. — это мусорная перелинковка.
		return array_values( array_diff( (array) $ids, array( $current ) ) );
	}

	private static function render_links( $ids, $heading ) {
		if ( ! $ids ) {
			return '';
		}
		$out  = '<nav class="arenda-seo-related" aria-label="' . esc_attr( $heading ) . '">';
		$out .= '<h2 class="arenda-seo-related__title">' . esc_html( $heading ) . '</h2><ul>';
		foreach ( $ids as $rid ) {
			$anchor = get_post_meta( $rid, '_aseo_anchor', true );
			if ( ! $anchor ) {
				$anchor = get_the_title( $rid );
			}
			$out .= '<li><a href="' . esc_url( get_permalink( $rid ) ) . '">' . esc_html( self::replace_vars( $anchor, $rid ) ) . '</a></li>';
		}
		return $out . '</ul></nav>';
	}

	public static function append_related( $content ) {
		if ( ! is_singular( self::post_types() ) || ! in_the_loop() || ! is_main_query() || is_front_page() ) {
			return $content;
		}
		$id = get_the_ID();
		if ( '1' !== self::opt( 'related_on', '1' ) || get_post_meta( $id, '_aseo_no_related', true ) ) {
			return $content;
		}
		if ( has_shortcode( $content, 'arenda_services' ) ) {
			return $content; // блок уже вставлен вручную.
		}
		return $content . self::render_links( self::related_ids( $id ), self::opt( 'related_heading', 'Другие услуги' ) );
	}

	public static function shortcode_services( $atts ) {
		$atts = shortcode_atts( array( 'title' => self::opt( 'related_heading', 'Наши услуги' ) ), $atts );
		$cur  = is_singular() ? get_the_ID() : 0;
		$ids  = array_values( array_diff( self::service_ids(), array( $cur ) ) );
		return self::render_links( $ids, $atts['title'] );
	}

	/* ------------------------------------------------------------------ */
	/* robots.txt                                                          */
	/* ------------------------------------------------------------------ */

	public static function robots_txt( $output, $public ) {
		if ( ! $public || false !== stripos( $output, 'sitemap:' ) ) {
			return $output;
		}
		$sitemap = self::other_seo_plugin() && defined( 'WPSEO_VERSION' )
			? home_url( '/sitemap_index.xml' )
			: home_url( '/wp-sitemap.xml' );
		return rtrim( $output ) . "\n\nSitemap: " . esc_url_raw( $sitemap ) . "\n";
	}

	/* ------------------------------------------------------------------ */
	/* Админка: предупреждения                                             */
	/* ------------------------------------------------------------------ */

	public static function admin_notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( '0' === (string) get_option( 'blog_public' ) ) {
			echo '<div class="notice notice-error"><p><strong>Arenda SEO:</strong> сайт закрыт от поисковиков! '
				. 'Снимите галочку «Попросить поисковые системы не индексировать сайт» в '
				. '<a href="' . esc_url( admin_url( 'options-reading.php' ) ) . '">Настройки → Чтение</a>. '
				. 'Пока она стоит, Яндекс и Google сайт не покажут.</p></div>';
		}
		if ( ! self::opt( 'city' ) || ! self::opt( 'phone' ) ) {
			echo '<div class="notice notice-warning"><p><strong>Arenda SEO:</strong> заполните город и телефон в '
				. '<a href="' . esc_url( admin_url( 'options-general.php?page=arenda-seo' ) ) . '">Настройки → Arenda SEO</a>.</p></div>';
		}
	}

	/* ------------------------------------------------------------------ */
	/* Админка: страница настроек                                          */
	/* ------------------------------------------------------------------ */

	private static function fields() {
		return array(
			'name'            => array( 'Название компании', 'Например: «Баня на колёсах»' ),
			'business_type'   => array( 'Тип бизнеса (schema.org)', 'LocalBusiness — подходит всегда' ),
			'city'            => array( 'Город (именительный)', 'Москва' ),
			'city_prep'       => array( 'Город для заголовков', '«в Москве и области» — подставляется в %city%' ),
			'region'          => array( 'Регион', 'Московская область' ),
			'area'            => array( 'Зона обслуживания', 'Москва и Московская область' ),
			'street'          => array( 'Адрес (улица, дом)', '' ),
			'phone'           => array( 'Телефон', '+7 900 000-00-00' ),
			'hours'           => array( 'Часы работы', 'Mo-Su 09:00-21:00' ),
			'price_range'     => array( 'Диапазон цен', 'от 3000 ₽' ),
			'lat'             => array( 'Широта', '55.7558' ),
			'lng'             => array( 'Долгота', '37.6173' ),
			'default_image'   => array( 'Картинка по умолчанию (URL)', 'Для соцсетей и микроразметки' ),
			'home_title'      => array( 'Title главной', 'Аренда бани на колёсах, банного чана и самовара в Москве — %name%' ),
			'home_desc'       => array( 'Description главной', '' ),
			'title_tpl'       => array( 'Шаблон Title страниц', '%title% %city% — от %price% ₽ | %name%' ),
			'desc_tpl'        => array( 'Шаблон Description страниц', '%title% %city%. Доставка и установка. Звоните: %phone%' ),
			'service_ids'     => array( 'ID страниц-услуг для перелинковки', 'Через запятую, в нужном порядке: 12, 45, 78' ),
			'related_heading' => array( 'Заголовок блока ссылок', 'Другие услуги' ),
			'related_on'      => array( 'Блок «Другие услуги» под страницами', '1 — включён, 0 — выключен' ),
		);
	}

	public static function admin_menu() {
		add_options_page( 'Arenda SEO', 'Arenda SEO', 'manage_options', 'arenda-seo', array( __CLASS__, 'settings_page' ) );
	}

	public static function register_settings() {
		register_setting( 'arenda_seo_group', self::OPT, array(
			'type'              => 'array',
			'sanitize_callback' => array( __CLASS__, 'sanitize' ),
		) );
	}

	public static function sanitize( $in ) {
		$out = array();
		foreach ( array_keys( self::fields() ) as $k ) {
			$v         = isset( $in[ $k ] ) ? wp_unslash( $in[ $k ] ) : '';
			$out[ $k ] = 'default_image' === $k ? esc_url_raw( $v ) : sanitize_text_field( $v );
		}
		return $out;
	}

	public static function settings_page() {
		echo '<div class="wrap"><h1>Arenda SEO</h1>';
		if ( self::other_seo_plugin() ) {
			echo '<div class="notice notice-info inline"><p>Найден другой SEO-плагин (Yoast / Rank Math / AIOSEO…). '
				. 'Title, Description и Open Graph выводит он; Arenda SEO добавляет только микроразметку, перелинковку и Sitemap в robots.txt.</p></div>';
		}
		echo '<p>Переменные для шаблонов: <code>%title%</code> <code>%city%</code> <code>%name%</code> <code>%phone%</code> <code>%price%</code>.</p>';
		echo '<form method="post" action="options.php">';
		settings_fields( 'arenda_seo_group' );
		echo '<table class="form-table" role="presentation">';
		foreach ( self::fields() as $k => $f ) {
			printf(
				'<tr><th scope="row"><label for="aseo_%1$s">%2$s</label></th><td><input type="text" class="large-text" id="aseo_%1$s" name="%3$s[%1$s]" value="%4$s" placeholder="%5$s" /></td></tr>',
				esc_attr( $k ),
				esc_html( $f[0] ),
				esc_attr( self::OPT ),
				esc_attr( self::opt( $k ) ),
				esc_attr( $f[1] )
			);
		}
		echo '</table>';
		submit_button();
		echo '</form></div>';
	}

	/* ------------------------------------------------------------------ */
	/* Админка: поля на каждой странице / товаре                           */
	/* ------------------------------------------------------------------ */

	public static function add_meta_box() {
		add_meta_box( 'arenda_seo', 'SEO (Arenda SEO)', array( __CLASS__, 'meta_box' ), self::post_types(), 'normal', 'high' );
	}

	public static function meta_box( $post ) {
		wp_nonce_field( 'arenda_seo_save', 'arenda_seo_nonce' );
		$f = array(
			'_aseo_title'  => array( 'Title (до 65 символов)', 'Аренда бани на колёсах в Москве — от 5000 ₽/сутки' ),
			'_aseo_desc'   => array( 'Description (до 160 символов)', 'Мобильная баня на колёсах с доставкой по Москве и области…' ),
			'_aseo_price'  => array( 'Цена от, ₽ (число)', '5000' ),
			'_aseo_anchor' => array( 'Текст ссылки на эту страницу в блоке перелинковки', 'Аренда бани на колёсах' ),
		);
		if ( self::other_seo_plugin() ) {
			unset( $f['_aseo_title'], $f['_aseo_desc'] );
			echo '<p><em>Title и Description заполняйте в вашем SEO-плагине.</em></p>';
		}
		foreach ( $f as $k => $l ) {
			printf(
				'<p><label for="%1$s"><strong>%2$s</strong></label><br /><input type="text" class="widefat" id="%1$s" name="%1$s" value="%3$s" placeholder="%4$s" /></p>',
				esc_attr( $k ),
				esc_html( $l[0] ),
				esc_attr( get_post_meta( $post->ID, $k, true ) ),
				esc_attr( $l[1] )
			);
		}
		printf(
			'<p><label><input type="checkbox" name="_aseo_no_related" value="1" %s /> Не показывать блок «Другие услуги» на этой странице</label></p>',
			checked( (bool) get_post_meta( $post->ID, '_aseo_no_related', true ), true, false )
		);
		printf( '<p class="description">ID этой страницы: <code>%d</code> (для списка услуг в настройках).</p>', (int) $post->ID );
	}

	public static function save_meta( $post_id, $post ) {
		if ( ! isset( $_POST['arenda_seo_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['arenda_seo_nonce'] ) ), 'arenda_seo_save' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		foreach ( array( '_aseo_title', '_aseo_desc', '_aseo_price', '_aseo_anchor' ) as $k ) {
			if ( ! isset( $_POST[ $k ] ) ) {
				continue;
			}
			$v = sanitize_text_field( wp_unslash( $_POST[ $k ] ) );
			if ( '' === $v ) {
				delete_post_meta( $post_id, $k );
			} else {
				update_post_meta( $post_id, $k, $v );
			}
		}
		if ( ! empty( $_POST['_aseo_no_related'] ) ) {
			update_post_meta( $post_id, '_aseo_no_related', '1' );
		} else {
			delete_post_meta( $post_id, '_aseo_no_related' );
		}
	}
}

Arenda_SEO::init();
