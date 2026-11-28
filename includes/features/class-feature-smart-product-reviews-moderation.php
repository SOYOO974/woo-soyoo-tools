<?php
/**
 * Feature: Smart Product Reviews Auto-Approval (Verified 5/5) & WordPress Email Noise Suppression.
 *
 * Originated from production validation on Jardin Naturel (`jardin-naturel.re`).
 *
 * Solves two structural WordPress / WooCommerce pitfalls on stores sending post-purchase review
 * requests with 5/5 stars pre-selected for 1-click mobile conversion:
 * 1. WordPress Core email noise & `comment_previously_approved` trap:
 *    - When `comments_notify = 1`, auto-approving a review replaces `notify_moderator` with
 *      `notify_post_author` ("New review published" sent to the product's WP author).
 *    - When `comment_previously_approved = 1`, a returning customer submitting a 2/5 review
 *      publishes immediately without moderation or email alert.
 * 2. Business & Omnibus / DGCCRF compliance risks:
 *    - Unhappy mobile shoppers sometimes forget to lower the pre-filled 5/5 rating while writing
 *      a SAV complaint in the comment body.
 *    - Bots or non-buyers submit `rating = 5` with spam URLs or unverified testimonials.
 *
 * Includes an automatic anti-duplicate guard on `after_setup_theme` (priority 20) if the active
 * theme already defines `jd_is_product_review_eligible_for_auto_approval`.
 *
 * @package WooSoyooTools
 */

namespace SOYOO\Tools\Features;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Feature_Smart_Product_Reviews_Moderation
 */
class Feature_Smart_Product_Reviews_Moderation {

	/**
	 * Nonce action for the 1-click pending reviews backlog processor in `WooCommerce > SOYOO Tools`.
	 */
	const MANUAL_ACTION_NONCE = 'soyoo_run_reviews_mod_nonce';

	/**
	 * Request-scoped cache for verified product buyer checks (`"product_id|user_id|email" => bool`)
	 * to avoid duplicate HPOS queries between `pre_comment_approved` and `comment_post`.
	 *
	 * @var array<string, bool>
	 */
	private static $buyer_cache = array();

	/**
	 * Register feature bootstrap.
	 *
	 * Defers runtime comment hook attachment to `after_setup_theme` (priority 20) so the active
	 * theme's `functions.php` has loaded before checking `jd_is_product_review_eligible_for_auto_approval`.
	 */
	public static function register() {
		if ( did_action( 'after_setup_theme' ) ) {
			self::boot_after_theme();
		} else {
			add_action( 'after_setup_theme', array( __CLASS__, 'boot_after_theme' ), 20 );
		}

		if ( is_admin() ) {
			add_action( 'admin_init', array( __CLASS__, 'handle_manual_backlog_trigger' ), 10 );
			add_action( 'admin_notices', array( __CLASS__, 'render_manual_backlog_notice' ) );
		}
	}

	/**
	 * Check whether the active theme already provides the Jardin Naturel implementation.
	 *
	 * @return bool
	 */
	public static function is_superseded_by_theme() {
		return function_exists( 'jd_is_product_review_eligible_for_auto_approval' )
			|| ( function_exists( 'has_filter' ) && false !== has_filter( 'pre_comment_approved', '_jd_auto_approve_five_star_product_reviews' ) );
	}

	/**
	 * Attach runtime moderation and notification hooks when not superseded by the active theme.
	 */
	public static function boot_after_theme() {
		if ( self::is_superseded_by_theme() ) {
			return;
		}

		add_filter( 'pre_comment_approved', array( __CLASS__, 'filter_pre_comment_approved' ), 20, 2 );
		add_action( 'comment_post', array( __CLASS__, 'finalize_auto_approved_product_review' ), 15, 2 );
		add_filter( 'notify_post_author', array( __CLASS__, 'suppress_product_review_author_notification' ), 20, 2 );
		add_filter( 'notify_moderator', array( __CLASS__, 'filter_product_review_moderator_notification' ), 20, 2 );
	}

	/**
	 * Normalize French UTF-8 text to lowercase ASCII tokens without accents or apostrophes.
	 *
	 * Works autonomously both inside WordPress (`remove_accents`) and in standalone CLI tests,
	 * including decomposed Unicode NFD diacritics from iOS / macOS keyboards.
	 *
	 * @param string $text Input plain text.
	 * @return string
	 */
	public static function normalize_review_text( $text ) {
		$norm = (string) $text;
		$norm = function_exists( 'mb_strtolower' ) ? mb_strtolower( $norm, 'UTF-8' ) : strtolower( $norm );

		if ( function_exists( 'remove_accents' ) ) {
			$norm = remove_accents( $norm );
		}

		$norm = strtr(
			$norm,
			array(
				'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a',
				'À' => 'a', 'Á' => 'a', 'Â' => 'a', 'Ã' => 'a', 'Ä' => 'a', 'Å' => 'a',
				'ç' => 'c', 'Ç' => 'c',
				'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
				'È' => 'e', 'É' => 'e', 'Ê' => 'e', 'Ë' => 'e',
				'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
				'Ì' => 'i', 'Í' => 'i', 'Î' => 'i', 'Ï' => 'i',
				'ñ' => 'n', 'Ñ' => 'n',
				'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
				'Ò' => 'o', 'Ó' => 'o', 'Ô' => 'o', 'Õ' => 'o', 'Ö' => 'o',
				'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
				'Ù' => 'u', 'Ú' => 'u', 'Û' => 'u', 'Ü' => 'u',
				'ý' => 'y', 'ÿ' => 'y', 'Ý' => 'y', 'Ÿ' => 'y',
				'œ' => 'oe', 'Œ' => 'oe', 'æ' => 'ae', 'Æ' => 'ae',
			)
		);

		// Strip Unicode NFD combining diacritical marks (Safari iOS / macOS).
		$norm = preg_replace( '/\p{Mn}+/u', '', $norm );

		// Turn typographic/straight apostrophes and slashes into spaces to isolate French clitics (e.g. "d'abîmé" -> "d abime").
		$norm = str_replace( array( '’', '‘', '\'', '`', '´', '\\' ), ' ', $norm );
		$norm = preg_replace( '/\s+/u', ' ', $norm );

		return trim( (string) $norm );
	}

	/**
	 * Multi-sector lexical & link filter (food, furniture, DIY/hardware, fashion, electronics).
	 *
	 * Detects URLs, HTML/JS/BBCode tags, emails, hard SAV/defect signals, and un-negated
	 * dissatisfaction/damage terms that require human moderation despite a 5/5 rating.
	 *
	 * @param string $content Raw `comment_content`.
	 * @return bool True if the review MUST be held in moderation (`0`), false if clean.
	 */
	public static function text_needs_manual_moderation( $content ) {
		$raw = is_scalar( $content ) ? (string) $content : '';
		if ( function_exists( 'wp_unslash' ) ) {
			$raw = wp_unslash( $raw );
		}

		if ( '' === trim( $raw ) ) {
			return false;
		}

		$decoded = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		// 1. External URLs, active HTML (`<a`, `<script`), BBCode (`[url`), or email addresses in the body.
		$link_or_spam_regex = '/(?:https?:\/\/|www\.|\[url\b|<a(?:\s|>|\/)|<script\b|[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,})/iu';
		if ( preg_match( $link_or_spam_regex, $raw ) || preg_match( $link_or_spam_regex, $decoded ) ) {
			return true;
		}

		$clean = function_exists( 'wp_strip_all_tags' ) ? trim( wp_strip_all_tags( $decoded ) ) : trim( strip_tags( $decoded ) );
		if ( '' === $clean ) {
			return false;
		}

		$norm = self::normalize_review_text( $clean );
		if ( '' === $norm ) {
			return false;
		}

		// 2. Hard SAV, refund, non-delivery, hygiene, cosmetic defect & hardware failure patterns (always held at 0).
		$hard_patterns = array(
			// Refunds, SAV, claims, missing or wrong items.
			'/\b(?:rembourse|rembourses|remboursee|remboursees|rembourser|remboursement|remboursements|reclamation|reclamations|sav|service client|services clients|service apres vente|service apres-vente|manquant|manquante|manquants|manquantes)\b/u',
			'/\b(?:pas recu|pas recue|pas recus|pas recues|jamais recu|jamais recue|jamais recus|jamais recues|non recu|non recue|non recus|non recues|erreur de|erreur dans|erreurs de|erreurs dans|mauvais produit|mauvais produits|mauvais article|mauvais articles)\b/u',
			// Severe dissatisfaction & fraud accusations.
			'/\b(?:arnaque|arnaques|escroquerie|escroqueries|honteux|honteuse|honteuses|inadmissible|inadmissibles|scandaleux|scandaleuse|scandaleuses|catastrophe|catastrophes|catastrophique|catastrophiques|horrible|horribles|mediocre|mediocres|ne recommande pas|n achetez pas|a fuir|a eviter|non conforme|pas conforme|tres decu|tres decue|tres decus|tres decues|vraiment decu|vraiment decue|produit nul|vraiment nul)\b/u',
			// Packaging integrity & leaks.
			'/\b(?:perce|percee|perces|percees|eventre|eventree|eventres|eventrees|troue|trouee|troues|trouees|trou|trous|fuite|fuites|ouvert|ouverte|ouverts|ouvertes)\b/u',
			// Food safety, expiration & pests.
			'/\b(?:moisi|moisie|moisis|moisies|moisissure|moisissures|rance|rances|perime|perimee|perimes|perimees|ddm depassee|ddm depassees|date depassee|dlc depassee|ddm courte|charancon|charancons|charencon|charencons|mite|mites|insecte|insectes|larve|larves|asticot|asticots|parasite|parasites|impropre|impropres|immangeable|immangeables|degoutant|degoutante|degoutants|degoutantes|infect|infecte|infects|infectes|mauvais gout|gout bizarre|odeur bizarre)\b/u',
			// Furniture, fashion & surface defects.
			'/\b(?:raye|rayee|rayes|rayees|rayure|rayures|fissure|fissuree|fissures|fissurees|tordu|tordue|tordus|tordues|dechire|dechiree|dechires|dechirees|dechirure|dechirures|decousu|decousue|decousus|decousues|tache|tachee|taches|tachees)\b/u',
			// Electronics, appliances & DIY completeness/malfunction.
			'/\b(?:en panne|pannes|tombe en panne|ne marche pas|ne marche plus|marche pas|ne fonctionne pas|ne fonctionne plus|fonctionne pas|dysfonctionnement|dysfonctionnements|defectueux|defectueuse|defectueuses|hors service|incomplet|incomplete|incomplets|incompletes|notice manquante|notices manquantes|manque la notice|piece manquante|pieces manquantes)\b/u',
		);

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Allow extending or customizing the hard moderation regex patterns tested against normalized review text.
			 *
			 * @param string[] $hard_patterns PCRE UTF-8 regexes matched against `$norm`.
			 * @param string   $norm          Lowercase accent-free normalized text.
			 * @param string   $raw           Original unslashed comment content.
			 */
			$hard_patterns = apply_filters( 'woo_soyoo_tools_review_hard_moderation_patterns', $hard_patterns, $norm, $raw );
		}

		if ( is_array( $hard_patterns ) ) {
			foreach ( $hard_patterns as $regex ) {
				if ( is_string( $regex ) && '' !== $regex && preg_match( $regex, $norm ) ) {
					return true;
				}
			}
		}

		// 3. Soft dissatisfaction / damage / delay terms: held at 0 UNLESS preceded within the same clause
		//    (40-byte window without strong punctuation `.!?;,`) by an explicit French negation
		//    ("aucun problème", "jamais déçue", "sans le moindre souci", "rien de cassé", "aucun retard").
		$soft_terms_regex = '/\b(probleme|problemes|souci|soucis|decu|decue|decus|decues|deception|deceptions|decevant|decevante|decevants|decevantes|casse|cassee|casses|cassees|abime|abimee|abimes|abimees|endommage|endommagee|endommages|endommagees|defaut|defauts|dommage|dommages|retard|retards)\b/u';

		if ( preg_match_all( $soft_terms_regex, $norm, $matches, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches[0] as $match ) {
				$byte_offset = (int) $match[1];
				$start       = max( 0, $byte_offset - 40 );

				// Advance past any UTF-8 continuation bytes (`10xxxxxx`) if a multi-byte symbol/emoji sits at `$start`.
				while ( $start < $byte_offset && ( ord( $norm[ $start ] ) & 0xC0 ) === 0x80 ) {
					++$start;
				}

				$before = substr( $norm, $start, $byte_offset - $start );

				// Prevent a mid-word slice (e.g. "re|pas") from creating a false leading `\b` word boundary.
				if ( $start > 0 && isset( $norm[ $start - 1 ] ) && ctype_alnum( $norm[ $start - 1 ] ) ) {
					$before = 'x' . $before;
				}

				if ( ! preg_match( '/\b(?:sans|aucun|aucune|pas|jamais|zero|rien|ni)\b[^.!?;,]*$/u', $before ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Verify whether the review author actually purchased the target WooCommerce product (HPOS & variations safe).
	 *
	 * Uses `wc_customer_bought_product()` as fast-path, backed by a bounded `wc_get_orders()` HPOS fallback
	 * (`billing_email` & `customer_id` on `wc_get_is_paid_statuses()`, limit 25) inspecting both
	 * `get_product_id()` and `get_variation_id()` for guest or ERP-imported orders missing from `wc_order_product_lookup`.
	 *
	 * @param string $email      Reviewer email address.
	 * @param int    $user_id    WordPress user ID (`0` for guests).
	 * @param int    $product_id Target WooCommerce product ID.
	 * @return bool
	 */
	public static function is_verified_product_buyer( $email, $user_id, $product_id ) {
		$product_id = absint( $product_id );
		$user_id    = absint( $user_id );
		$email      = is_string( $email ) ? sanitize_email( strtolower( trim( $email ) ) ) : '';

		if ( '' === $email && $user_id > 0 && function_exists( 'get_userdata' ) ) {
			$user = get_userdata( $user_id );
			if ( $user instanceof \WP_User && ! empty( $user->user_email ) ) {
				$email = sanitize_email( strtolower( trim( $user->user_email ) ) );
			}
		}

		if ( $product_id <= 0 || ( '' === $email && $user_id <= 0 ) ) {
			return false;
		}

		$cache_key = $product_id . '|' . $user_id . '|' . $email;
		if ( array_key_exists( $cache_key, self::$buyer_cache ) ) {
			return self::$buyer_cache[ $cache_key ];
		}

		// 1. Native WooCommerce lookup table fast-path.
		if ( function_exists( 'wc_customer_bought_product' ) && wc_customer_bought_product( $email, $user_id, $product_id ) ) {
			self::$buyer_cache[ $cache_key ] = true;
			return true;
		}

		// 2. HPOS & variation-aware fallback via `wc_get_orders()`.
		if ( ! function_exists( 'wc_get_orders' ) ) {
			self::$buyer_cache[ $cache_key ] = false;
			return false;
		}

		$paid_statuses = function_exists( 'wc_get_is_paid_statuses' ) ? wc_get_is_paid_statuses() : array( 'processing', 'completed' );
		$matched_ids   = array();

		if ( '' !== $email ) {
			$by_email = wc_get_orders(
				array(
					'billing_email' => $email,
					'status'        => $paid_statuses,
					'type'          => 'shop_order',
					'limit'         => 25,
					'return'        => 'ids',
				)
			);
			if ( is_array( $by_email ) ) {
				$matched_ids = array_merge( $matched_ids, $by_email );
			}
		}

		if ( $user_id > 0 ) {
			$by_user = wc_get_orders(
				array(
					'customer_id' => $user_id,
					'status'      => $paid_statuses,
					'type'        => 'shop_order',
					'limit'       => 25,
					'return'      => 'ids',
				)
			);
			if ( is_array( $by_user ) ) {
				$matched_ids = array_merge( $matched_ids, $by_user );
			}
		}

		$matched_ids = array_unique( array_filter( array_map( 'absint', $matched_ids ) ) );

		foreach ( $matched_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order || ! is_a( $order, 'WC_Order' ) || is_a( $order, 'WC_Order_Refund' ) ) {
				continue;
			}

			foreach ( $order->get_items() as $item ) {
				if ( ! is_a( $item, 'WC_Order_Item_Product' ) ) {
					continue;
				}

				if ( (int) $item->get_product_id() === $product_id || (int) $item->get_variation_id() === $product_id ) {
					self::$buyer_cache[ $cache_key ] = true;
					return true;
				}
			}
		}

		self::$buyer_cache[ $cache_key ] = false;
		return false;
	}

	/**
	 * Evaluate whether a product review qualifies for silent auto-approval:
	 * strictly 5/5 + clean content (no link/SAV signal) + verified product buyer.
	 *
	 * @param int    $product_id   WooCommerce product ID.
	 * @param int    $rating       Submitted star rating.
	 * @param string $content      Review text content.
	 * @param string $author_email Reviewer email.
	 * @param int    $user_id      WordPress user ID.
	 * @return array{eligible: bool, reason: string}
	 */
	public static function evaluate_review_eligibility( $product_id, $rating, $content, $author_email, $user_id = 0 ) {
		if ( 5 !== (int) $rating ) {
			return array(
				'eligible' => false,
				'reason'   => 'rating_below_5',
			);
		}

		if ( self::text_needs_manual_moderation( $content ) ) {
			return array(
				'eligible' => false,
				'reason'   => 'flagged_content',
			);
		}

		if ( ! self::is_verified_product_buyer( $author_email, $user_id, $product_id ) ) {
			return array(
				'eligible' => false,
				'reason'   => 'unverified_buyer',
			);
		}

		return array(
			'eligible' => true,
			'reason'   => 'ok',
		);
	}

	/**
	 * Filter `pre_comment_approved` (priority 20) for `product` reviews.
	 *
	 * - Never overrides `WP_Error`, `'spam'`, `'trash'`, or users with `moderate_comments`.
	 * - Holds nested replies (`comment_parent > 0`), ratings 1..4/5 (even if `comment_previously_approved = 1`),
	 *   SAV/link-flagged texts, and unverified buyers at `0` (pending moderation).
	 * - Auto-approves (`1`) strictly 5/5 clean reviews from verified buyers.
	 *
	 * @param int|string|\WP_Error $approved    Initial approval decision from WordPress Core.
	 * @param array                $commentdata Comment payload being inserted.
	 * @return int|string|\WP_Error
	 */
	public static function filter_pre_comment_approved( $approved, $commentdata ) {
		if ( is_wp_error( $approved ) || 'spam' === $approved || 'trash' === $approved ) {
			return $approved;
		}

		$post_id = ! empty( $commentdata['comment_post_ID'] ) ? absint( $commentdata['comment_post_ID'] ) : 0;
		if ( $post_id <= 0 || 'product' !== get_post_type( $post_id ) ) {
			return $approved;
		}

		if ( current_user_can( 'moderate_comments' ) ) {
			return $approved;
		}

		if ( ! empty( $commentdata['comment_parent'] ) && absint( $commentdata['comment_parent'] ) > 0 ) {
			return 0;
		}

		$rating = 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only rating inspection inside WordPress comment submission pipeline.
		if ( isset( $_POST['rating'] ) && is_scalar( $_POST['rating'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$raw_rating = trim( sanitize_text_field( wp_unslash( (string) $_POST['rating'] ) ) );
			$rating     = preg_match( '/^[1-5]$/', $raw_rating ) ? (int) $raw_rating : 0;
		} elseif ( isset( $commentdata['comment_meta']['rating'] ) && is_scalar( $commentdata['comment_meta']['rating'] ) ) {
			$raw_rating = trim( (string) $commentdata['comment_meta']['rating'] );
			$rating     = preg_match( '/^[1-5]$/', $raw_rating ) ? (int) $raw_rating : 0;
		} elseif ( isset( $commentdata['rating'] ) && is_scalar( $commentdata['rating'] ) ) {
			$raw_rating = trim( (string) $commentdata['rating'] );
			$rating     = preg_match( '/^[1-5]$/', $raw_rating ) ? (int) $raw_rating : 0;
		}

		$content = isset( $commentdata['comment_content'] ) ? (string) $commentdata['comment_content'] : '';
		$email   = isset( $commentdata['comment_author_email'] ) ? (string) $commentdata['comment_author_email'] : '';
		$user_id = ! empty( $commentdata['user_ID'] )
			? absint( $commentdata['user_ID'] )
			: ( ! empty( $commentdata['user_id'] ) ? absint( $commentdata['user_id'] ) : 0 );

		$check = self::evaluate_review_eligibility( $post_id, $rating, $content, $email, $user_id );

		return $check['eligible'] ? 1 : 0;
	}

	/**
	 * Post-insertion synchronization (`comment_post`, priority 15):
	 * Ensures `verified = 1` comment meta (including HPOS/ERP fallback buyers) and immediately
	 * refreshes `_wc_average_rating` and `_wc_review_count` via `WC_Comments::clear_transients()`.
	 *
	 * @param int        $comment_id       Inserted comment ID.
	 * @param int|string $comment_approved Approval status (`'1'`, `'0'`, `'spam'`).
	 */
	public static function finalize_auto_approved_product_review( $comment_id, $comment_approved ) {
		if ( '1' !== (string) $comment_approved ) {
			return;
		}

		$comment = get_comment( $comment_id );
		if ( ! $comment || empty( $comment->comment_post_ID ) || 'product' !== get_post_type( $comment->comment_post_ID ) ) {
			return;
		}

		$product_id = (int) $comment->comment_post_ID;
		if ( self::is_verified_product_buyer( $comment->comment_author_email, (int) $comment->user_id, $product_id ) ) {
			update_comment_meta( (int) $comment_id, 'verified', 1 );
		}

		if ( class_exists( 'WC_Comments' ) ) {
			\WC_Comments::clear_transients( $product_id );
		}
	}

	/**
	 * Suppress WordPress Core's parasitic "New comment/review on your post" email (`notify_post_author`, priority 20)
	 * sent to the WordPress author of the `product` post whenever a review is auto-approved or manually approved.
	 *
	 * @param bool $maybe_notify Default WordPress decision.
	 * @param int  $comment_id   Comment ID.
	 * @return bool
	 */
	public static function suppress_product_review_author_notification( $maybe_notify, $comment_id ) {
		$comment = get_comment( $comment_id );
		if ( $comment && ! empty( $comment->comment_post_ID ) && 'product' === get_post_type( $comment->comment_post_ID ) ) {
			return false;
		}

		return $maybe_notify;
	}

	/**
	 * Control moderator email alerts on `product` reviews (`notify_moderator`, priority 20):
	 * - Total silence (`false`) on auto-approved 5/5 reviews (`'1'`), `'spam'`, and `'trash'`.
	 * - Guaranteed email alert (`true`) on every review held in moderation (`'0'` : ratings 1..4/5, SAV/link, non-buyer).
	 *
	 * @param bool $maybe_notify Default WordPress decision.
	 * @param int  $comment_id   Comment ID.
	 * @return bool
	 */
	public static function filter_product_review_moderator_notification( $maybe_notify, $comment_id ) {
		$comment = get_comment( $comment_id );
		if ( ! $comment || empty( $comment->comment_post_ID ) || 'product' !== get_post_type( $comment->comment_post_ID ) ) {
			return $maybe_notify;
		}

		if ( '0' === (string) $comment->comment_approved ) {
			return true;
		}

		return false;
	}

	/**
	 * Count product reviews currently awaiting moderation (`status = 'hold'`) for the admin UI badge.
	 *
	 * @return int
	 */
	public static function get_pending_product_reviews_count() {
		if ( ! function_exists( 'get_comments' ) ) {
			return 0;
		}

		return (int) get_comments(
			array(
				'status'       => 'hold',
				'post_type'    => 'product',
				'type__not_in' => array( 'order_note', 'webhook_delivery', 'action_log' ),
				'count'        => true,
			)
		);
	}

	/**
	 * Build the nonce-protected admin URL for the 1-click pending product reviews processor.
	 *
	 * @return string
	 */
	public static function get_manual_trigger_url() {
		return wp_nonce_url(
			add_query_arg(
				array(
					'page'                  => 'woo-soyoo-tools',
					'soyoo_run_reviews_mod' => '1',
				),
				admin_url( 'admin.php' )
			),
			self::MANUAL_ACTION_NONCE
		);
	}

	/**
	 * Analyze all pending (`'hold'`) product reviews, silently approve eligible 5/5 verified reviews
	 * (with both `notify_post_author` and `notify_moderator` muted), update `verified` meta,
	 * flush WooCommerce transients for touched products, and return an exact breakdown by reason.
	 *
	 * @return array{
	 *     scanned: int,
	 *     approved: int,
	 *     held_rating_below_5: int,
	 *     held_flagged_content: int,
	 *     held_unverified_buyer: int,
	 *     held_nested_reply: int
	 * }
	 */
	public static function process_pending_reviews_backlog() {
		$stats = array(
			'scanned'               => 0,
			'approved'              => 0,
			'held_rating_below_5'   => 0,
			'held_flagged_content'  => 0,
			'held_unverified_buyer' => 0,
			'held_nested_reply'     => 0,
		);

		$pending_comments = get_comments(
			array(
				'status'       => 'hold',
				'post_type'    => 'product',
				'type__not_in' => array( 'order_note', 'webhook_delivery', 'action_log' ),
				'number'       => 2000,
				'orderby'      => 'comment_ID',
				'order'        => 'ASC',
			)
		);

		if ( empty( $pending_comments ) || ! is_array( $pending_comments ) ) {
			return $stats;
		}

		$affected_products = array();

		add_filter( 'notify_post_author', '__return_false', 9999 );
		add_filter( 'notify_moderator', '__return_false', 9999 );

		try {
			foreach ( $pending_comments as $comment ) {
				if ( ! ( $comment instanceof \WP_Comment ) ) {
					continue;
				}

				++$stats['scanned'];

				if ( (int) $comment->comment_parent > 0 ) {
					++$stats['held_nested_reply'];
					continue;
				}

				$comment_id = (int) $comment->comment_ID;
				$product_id = (int) $comment->comment_post_ID;
				$raw_rating = get_comment_meta( $comment_id, 'rating', true );
				$rating     = ( is_scalar( $raw_rating ) && preg_match( '/^[1-5]$/', trim( (string) $raw_rating ) ) )
					? (int) trim( (string) $raw_rating )
					: 0;

				$check = self::evaluate_review_eligibility(
					$product_id,
					$rating,
					(string) $comment->comment_content,
					(string) $comment->comment_author_email,
					(int) $comment->user_id
				);

				if ( ! $check['eligible'] ) {
					if ( 'rating_below_5' === $check['reason'] ) {
						++$stats['held_rating_below_5'];
					} elseif ( 'flagged_content' === $check['reason'] ) {
						++$stats['held_flagged_content'];
					} else {
						++$stats['held_unverified_buyer'];
					}
					continue;
				}

				if ( wp_set_comment_status( $comment_id, 'approve' ) ) {
					update_comment_meta( $comment_id, 'verified', 1 );
					$affected_products[ $product_id ] = true;
					++$stats['approved'];
				}
			}
		} finally {
			remove_filter( 'notify_post_author', '__return_false', 9999 );
			remove_filter( 'notify_moderator', '__return_false', 9999 );
		}

		if ( ! empty( $affected_products ) && class_exists( 'WC_Comments' ) ) {
			foreach ( array_keys( $affected_products ) as $prod_id ) {
				\WC_Comments::clear_transients( (int) $prod_id );
			}
		}

		return $stats;
	}

	/**
	 * Handle manual 1-click backlog processing trigger (`?page=woo-soyoo-tools&soyoo_run_reviews_mod=1&_wpnonce=...`).
	 */
	public static function handle_manual_backlog_trigger() {
		if ( ! isset( $_GET['soyoo_run_reviews_mod'] ) || '1' !== (string) $_GET['soyoo_run_reviews_mod'] ) {
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}

		check_admin_referer( self::MANUAL_ACTION_NONCE );

		$stats = self::process_pending_reviews_backlog();

		$redirect_url = add_query_arg(
			array(
				'page'                   => 'woo-soyoo-tools',
				'soyoo_reviews_mod_done' => '1',
				'rev_scanned'            => (int) $stats['scanned'],
				'rev_approved'           => (int) $stats['approved'],
				'rev_low_rating'         => (int) $stats['held_rating_below_5'],
				'rev_flagged'            => (int) $stats['held_flagged_content'],
				'rev_unverified'         => (int) $stats['held_unverified_buyer'],
				'rev_replies'            => (int) $stats['held_nested_reply'],
			),
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Format the human-readable HTML summary sentence for the manual backlog processing result.
	 *
	 * @param int $scanned    Total pending product reviews inspected.
	 * @param int $approved   Count auto-approved silently.
	 * @param int $low_rating Count held due to rating < 5/5.
	 * @param int $flagged    Count held due to SAV/link signal.
	 * @param int $unverified Count held due to unverified buyer.
	 * @param int $replies    Count held due to nested reply (`comment_parent > 0`).
	 * @return string Safe HTML string.
	 */
	public static function format_backlog_summary_html( $scanned, $approved, $low_rating, $flagged, $unverified, $replies = 0 ) {
		$scanned    = absint( $scanned );
		$approved   = absint( $approved );
		$low_rating = absint( $low_rating );
		$flagged    = absint( $flagged );
		$unverified = absint( $unverified );
		$replies    = absint( $replies );

		if ( 0 === $scanned ) {
			return '<strong>Tri des avis produits terminé :</strong> aucun avis produit n’était en attente de modération.';
		}

		$held_total = $low_rating + $flagged + $unverified + $replies;
		$reasons    = array(
			sprintf( '%d note &lt; 5/5', $low_rating ),
			sprintf( '%d signal SAV ou lien', $flagged ),
			sprintf( '%d acheteur non vérifié', $unverified ),
		);

		if ( $replies > 0 ) {
			$reasons[] = sprintf( '%d réponse imbriquée', $replies );
		}

		return sprintf(
			'<strong>Tri des avis en attente exécuté (%d analysé(s)) :</strong> %d avis 5/5 vérifié(s) approuvé(s) sans notification — %d maintenu(s) en modération (%s).',
			$scanned,
			$approved,
			$held_total,
			implode( ', ', $reasons )
		);
	}

	/**
	 * Render standard WordPress admin notice if manual backlog trigger completes outside the SOYOO Tools screen.
	 */
	public static function render_manual_backlog_notice() {
		if ( ! isset( $_GET['soyoo_reviews_mod_done'] ) || '1' !== (string) $_GET['soyoo_reviews_mod_done'] ) {
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$summary_html = self::format_backlog_summary_html(
			isset( $_GET['rev_scanned'] ) ? absint( $_GET['rev_scanned'] ) : 0,
			isset( $_GET['rev_approved'] ) ? absint( $_GET['rev_approved'] ) : 0,
			isset( $_GET['rev_low_rating'] ) ? absint( $_GET['rev_low_rating'] ) : 0,
			isset( $_GET['rev_flagged'] ) ? absint( $_GET['rev_flagged'] ) : 0,
			isset( $_GET['rev_unverified'] ) ? absint( $_GET['rev_unverified'] ) : 0,
			isset( $_GET['rev_replies'] ) ? absint( $_GET['rev_replies'] ) : 0
		);

		printf(
			'<div class="notice notice-success is-dismissible wst-banner-notice wst-banner-notice--success"><p>%s</p></div>',
			wp_kses_post( $summary_html )
		);
	}
}
