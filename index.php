/**
 * AEO AI Visibility Booster - from Imran Siddiq - https://learn.websquadron.co.uk
 */

if ( ! defined('ABSPATH') ) exit;

class AIV_Clarity_Ultra {
    const OPTION = 'aiv_ultra_settings';
    const NONCE  = 'aiv_ultra_nonce';

public function __construct() {
    // 1) Disable WordPress core sitemaps entirely (/wp-sitemap.xml and friends)
    add_filter('wp_sitemaps_enabled', '__return_false');

    // 2) Kill canonical redirects for our virtual endpoints so WP (or plugins)
    //    won’t bounce /sitemap.xml or /llms.txt anywhere else.
    add_filter('redirect_canonical', [$this, 'bypass_canonical_for_virtual'], 0, 2);

    // (Extra belt & braces) If the core redirect helper is present, remove it.
    add_action('init', function () {
        if (function_exists('wp_sitemaps_redirect')) {
            remove_action('template_redirect', 'wp_sitemaps_redirect');
        }
    }, 9);

    add_action('admin_menu',        [$this, 'menu']);
    add_action('admin_init',        [$this, 'maybe_save']);

    // 3) Serve virtual files at the earliest possible moment on template_redirect.
    add_action('template_redirect', [$this, 'serve_virtual_files'], 0);

    add_filter('robots_txt',        [$this, 'extend_robots_txt'], 99, 2);
    add_action('wp_head',           [$this, 'maybe_output_faq_schema'], 1);
	add_action('wp_head', [$this, 'maybe_output_org_schema'], 2);
}

    /* ---------------- Defaults & Settings ---------------- */

    private function defaults() {
        return [
            // Business basics
            'business_name' => '',
            'phone'         => '',
            'logo_url'      => '',
            'locality'      => '',
            'country'       => '',
            'area_served'   => 'Global',
			'entity_type'   => 'Organization', // or 'LocalBusiness'

            // Key page paths (used in llms.txt) — “Updates” renamed to “Blog”
            'path_services' => '/services',
            'path_pricing'  => '/pricing',
            'path_faq'      => '/faq',
            'path_contact'  => '/contact',
            'path_blog'     => '/blog',    // rename from updates → blog

            // Per-path descriptions (appear in llms.txt)
            'desc_services' => 'Our main services.',
            'desc_pricing'  => 'Pricing & packages.',
            'desc_faq'      => 'Common questions & answers.',
            'desc_contact'  => 'How to reach us.',
            'desc_blog'     => 'Recent updates & wins.',

            // Extra LLMS lines (path or full URL + 2+ spaces + description)
            'extra_llms'    => "",

            // Sitemaps
			'post_types'        => [],          // post types to include if we serve a sitemap
			'sitemap_max_items' => 'all',       // per type: number or "all"
			'extra_urls'        => '',          // one per line (absolute or relative)
			'exclude_urls'      => '',          // one per line (absolute or relative; supports trailing * for prefix)
			'existing_sitemap'  => '',          // URL from SEO plugin (Yoast/RankMath/etc.)

            // Virtual serving toggles
            'serve_llms'    => '1',             // /llms.txt
            'serve_sitemap' => '1',             // /sitemap.xml
            'extend_robots' => '1',             // append guidance to virtual robots

            // FAQ – Manual Q&A
            'faq_text'      => "Q: Do you offer free quotes?\nA: Yes, we reply within 24 hours.\n\nQ: Do you work evenings/weekends?\nA: We can arrange this by request.\n",
            'faq_page_ids'  => '',              // inject manual JSON-LD on these page IDs

            // FAQ – Auto from page content
            'faq_auto_enable'    => '0',        // read on-page FAQ and build schema
            'faq_mode'           => 'preset_elementor', // elementor, gutenberg, simple, custom
            'faq_container_class'=> 'aiv-faq',  // class on the FAQ section (no dot)
            'faq_q_selector'     => 'h3',       // for simple/custom
            'faq_a_selector'     => 'next',     // 'next' = next paragraph after the question (for simple/custom)
            'faq_auto_pages_ids' => '',         // limit auto injection (blank = any page containing the class)
        ];
    }

    private function get_settings() {
        $saved = get_option(self::OPTION, []);
        $defs  = $this->defaults();

        // Back-compat: if an older option used path_updates, map it to blog
        if (!empty($saved['path_updates']) && empty($saved['path_blog'])) {
            $saved['path_blog'] = $saved['path_updates'];
        }
        if (!isset($saved['post_types']) || !is_array($saved['post_types'])) $saved['post_types'] = [];

        return wp_parse_args($saved, $defs);
    }

    private function sanitize($in) {
        $out = [];
$txt = [
  // basics
  'business_name','phone','logo_url','locality','country','area_served','entity_type',
  // key paths
  'path_services','path_pricing','path_faq','path_contact','path_blog',
  // per-path descriptions
  'desc_services','desc_pricing','desc_faq','desc_contact','desc_blog',
  // extras
  'extra_llms','extra_urls','exclude_urls','existing_sitemap','faq_text','faq_page_ids',
  // faq auto
  'faq_container_class','faq_q_selector','faq_a_selector','faq_auto_pages_ids',
  'sitemap_max_items','faq_mode'
];
        foreach ($txt as $k) {
            if (!isset($in[$k])) { $out[$k] = ''; continue; }
            if (in_array($k, ['extra_urls','exclude_urls','faq_text','extra_llms'], true)) {
                $out[$k] = trim(str_replace("\r", '', $in[$k]));
            } elseif (in_array($k, ['logo_url', 'existing_sitemap'], true)) {
                $out[$k] = esc_url_raw($in[$k]);
            } else {
                $out[$k] = sanitize_text_field($in[$k]);
            }
        }
		$allowed_types = ['Organization','LocalBusiness'];
$out['entity_type'] = in_array(($in['entity_type'] ?? 'Organization'), $allowed_types, true)
    ? $in['entity_type']
    : 'Organization';

        $out['post_types'] = isset($in['post_types']) && is_array($in['post_types'])
            ? array_values(array_unique(array_map('sanitize_key',$in['post_types']))) : [];

        foreach (['serve_llms','serve_sitemap','extend_robots','faq_auto_enable'] as $k) {
            $out[$k] = !empty($in[$k]) ? '1' : '0';
        }

        $out['faq_container_class'] = ltrim($out['faq_container_class'], '. ');
        return $out;
    }

    /* ---------------- Admin UI ---------------- */

    public function menu() {
        add_management_page(
            'AI Visibility',
            'AI Visibility',
            'manage_options',
            'aiv-ultra',
            [$this, 'render']
        );
    }

    private function seo_plugin_notes() {
        $notes = [];
        if (defined('WPSEO_VERSION'))     $notes[] = 'Yoast SEO detected';
        if (defined('RANK_MATH_VERSION')) $notes[] = 'RankMath detected';
        if (defined('SLIM_SEO_VERSION'))  $notes[] = 'Slim SEO detected';
        return $notes;
    }

    public function maybe_save() {
        if (!current_user_can('manage_options')) return;
        if (empty($_POST[self::NONCE]) || !wp_verify_nonce($_POST[self::NONCE], self::NONCE)) return;
        if (!isset($_POST['aiv_save'])) return;
        update_option(self::OPTION, $this->sanitize($_POST));
        add_action('admin_notices', function(){
            echo '<div class="notice notice-success is-dismissible"><p><strong>AI Visibility:</strong> Settings saved.</p></div>';
        });
    }

    public function render() {
        if (!current_user_can('manage_options')) return;

        $s        = $this->get_settings();
        $home     = rtrim(site_url(), '/');
        $robots   = $this->generate_robots_txt($s, $home);
        $llms     = $this->generate_llms_txt($s, $home);
        $__groups = $this->gather_urls_by_type($s, $home);
		$sitemap  = $this->generate_sitemap_index_xml_from_groups($__groups, $home);
        $faq_prev = $this->generate_faq_jsonld_preview($s); // preview of MANUAL pairs

        $all_pts  = get_post_types(['public' => true], 'objects');
        unset($all_pts['attachment']);

        $physical_robots_exists = file_exists(ABSPATH.'robots.txt');
        $seo_notes = $this->seo_plugin_notes();

        // Inline CSS: white panel, blue headers, 40px section spacing, 1.3em line-height, accordion styling
        ?>
        <style>
            .aiv-helper {
				background:#eef6ff;
				border:1px solid #e6e6e6;
				padding:10px 12px;
				border-radius:0px;
				margin-top:10px;
			}
			.aiv-helper code { background:#eef6ff; }
			.aiv-helper pre {
				background:#fff;
				border:1px solid #e6e6e6;
				padding:10px;
				overflow:auto;
				margin:8px 0 0 0;
			}

			.aiv-wrap { background:#fff; padding:22px 24px; border:1px solid #e6e6e6; border-radius:0px; }
            .aiv-wrap * { line-height:1.3em; }
            .aiv-wrap h1, .aiv-wrap h2, .aiv-wrap h3 { color:#0a66cc; }
            .aiv-wrap h2 { margin-top:10px; }
            .aiv-wrap h3 { margin-top:26px; }
            .aiv-wrap .description { color:#333; }
            .aiv-quicklinks { margin:10px 0 18px; padding:10px 12px; background:#f6fbff; border:1px solid #d8ecff; border-radius:0px; }
            .aiv-decision { padding:10px 14px; margin-top:0px; margin-bottom:18px; background:#f8faff; border:1px solid #e4eaff; border-radius:0px; }
            .aiv-note { font-size:12px; color:#444; }
            .aiv-wrap { font-size: 13px; }
            .aiv-wrap h1 { font-size: 21px; }
            .aiv-wrap h2 { font-size: 17px; }
            .aiv-wrap h3 { font-size: 15px; }
            .aiv-wrap .description, .aiv-note { font-size: 13px; }

            /* Accordion (native <details>) – compact stack, no gaps */
            .aiv-acc { margin:0; border:1px solid #e6e6e6; border-radius:0; background:#fff; }
            .aiv-acc + .aiv-acc { border-top:0; } /* share borders */
            .aiv-acc:first-of-type { border-top-left-radius:0px; border-top-right-radius:0px; }
            .aiv-acc:last-of-type  { border-bottom-left-radius:0px; border-bottom-right-radius:0px; }

            .aiv-acc > summary {
                cursor:pointer; list-style:none; padding:12px 14px 12px 34px; margin:0;
                font-weight:600; color:#0a66cc; position:relative;
                background:#eef6ff;  /* light blue header by default */
            }
            .aiv-acc > summary::-webkit-details-marker { display:none; }
            .aiv-acc > summary::before {
                content:"▸"; position:absolute; left:12px; top:50%; transform:translateY(-50%);
                font-size:14px; line-height:1;
                color:#0a66cc;
            }
            .aiv-acc[open] > summary::before { content:"▾"; }
            .aiv-acc[open] > summary { background:#e3f0ff; border-bottom:1px solid #e6e6e6; }

            .aiv-acc .aiv-acc-body { padding:14px; background:#fff; }
            .aiv-acc .form-table th { width:220px; }
            .aiv-acc .form-table td .description { margin-top:6px; display:block; }
            .aiv-acc .desc-list { margin:6px 0 10px 18px; }
            .aiv-acc code { background: transparent}
            .aiv-acc summary:focus { outline:2px solid transparent; outline-offset:2px; border-radius:0px; }

			/* Put path + description inputs side by side */
			.aiv-path-row {
			  display: flex;
			  align-items: center;
			  gap: 10px; /* space between them */
			}

			.aiv-path-row input.path-input {
			  width: 180px; /* adjust as you like */
			}

			.aiv-path-row input.desc-input {
			  flex: 1; /* takes remaining space */
			  min-width: 400px; /* ensures it's not too small */
			}

			/* Donate button hover */
.aiv-wrap .donate-btn{
  background:#f4f4f4; color:#000; border:1px solid #d0d0ce;
  text-decoration:none; padding:0 12px; transition:background-color .12s ease, border-color .12s ease;
}
.aiv-wrap .donate-btn:hover,
.aiv-wrap .donate-btn:focus{
  background:#e9e9e7;            /* slightly darker than #f4f4f4 */
  border-color:#c6c6c3;           /* slightly darker than #d0d0ce */
  color:#000; text-decoration:none;
}

        </style>

        <div class="wrap aiv-wrap">
            <h1>AEO AI-Visibility Booster</h1>

<div class="aiv-quicklinks">
    <strong>Quick test links:</strong>
    <a href="<?php echo esc_url($home.'/robots.txt'); ?>" target="_blank" rel="noopener">robots.txt</a> •
    <a href="<?php echo esc_url($home.'/sitemap.xml'); ?>" target="_blank" rel="noopener">sitemap.xml</a> •
    <a href="<?php echo esc_url($home.'/llms.txt'); ?>" target="_blank" rel="noopener">llms.txt</a>
    <?php
    // Also show per-type sitemap links (e.g., page-sitemap.xml, post-sitemap.xml)
    if ($s['serve_sitemap'] === '1' && !empty($__groups) && is_array($__groups)) {
        $links = [];
        foreach ($__groups as $type => $items) {
            $slug = sanitize_key($type);
            $links[] = '<a href="' . esc_url(trailingslashit($home) . $slug . '-sitemap.xml') . '" target="_blank" rel="noopener">'
                     . esc_html($slug . '-sitemap.xml') . '</a>';
        }
        if (!empty($links)) {
            echo ' • ' . implode(' • ', $links);
        }
    }
    ?>
</div>

           <?php if (!empty($seo_notes)): ?>
                <div class="notice notice-info"><p><strong>Heads-up:</strong> <?php echo esc_html(implode(' / ', $seo_notes)); ?>. We’ll explain what to do if your SEO plugin also creates a robots.txt or sitemap.</p></div>
            <?php endif; ?>

            <!-- Decision Helper: short, plain-English choices -->
<?php if (false): ?>
<div class="aiv-decision">
    <p style="margin:.4em 0;"><strong>Decision Helper (what to pick):</strong></p>
    <ul style="margin:.2em 0 .6em 1.2em;">
        <li><strong>Sitemap:</strong> If your SEO plugin gives you a sitemap URL, paste it below and <em>UNcheck</em> “Serve /sitemap.xml”. If you don’t have one, <em>keep it checked</em> so we provide it.</li>
        <li><strong>robots.txt:</strong> SEO plugins usually output <em>virtual</em> robots.txt and not a physical file in your site. If you leave “Extend robots.txt” <em>checked</em>, it will add AI tool lines and will ensure no duplicate lines occur.</li>
        <li><strong>FAQ Schema:</strong> You can use <em>Manual</em> (paste Q&A here) and/or <em>Auto</em> (we read your on-page FAQ accordion). If both are present on the same page, they’ll combine. Try not to duplicate the same questions.</li>
    </ul>
</div>
<?php endif; ?>

            <form method="post">
                <?php wp_nonce_field(self::NONCE, self::NONCE); ?>

                <!-- ACCORDION: 1) Site Basics -->
                <details class="aiv-acc" open>
                    <summary>1) Site Basics <em>(recommended)</em></summary>
                    <div class="aiv-acc-body">
                        <ul class="description" style="max-width:880px;">
                            <li><strong>What:</strong> Your business details (who/where).</li>
                            <li><strong>Why:</strong> Used in helper files so crawlers connect your brand to your pages.</li>
                            <li><strong>How:</strong> Fill once; you can edit anytime.</li>
                        </ul>
                        <table class="form-table">
                            <tr><th>Business Name</th><td><input class="regular-text" name="business_name" value="<?php echo esc_attr($s['business_name']); ?>"></td></tr>
						<tr>
  <th>Entity Type</th>
  <td>
    <select name="entity_type">
      <option value="Organization"  <?php selected($s['entity_type'],'Organization');  ?>>Organization (default)</option>
      <option value="LocalBusiness" <?php selected($s['entity_type'],'LocalBusiness'); ?>>Local Business</option>
    </select>
    <p class="description">
      Choose <strong>Local Business</strong> if you serve a specific locality (shop, clinic, trades, agency, etc.).
      Otherwise use <strong>Organization</strong>.
    </p>
  </td>
</tr>
                            <tr><th>Phone</th><td><input class="regular-text" name="phone" value="<?php echo esc_attr($s['phone']); ?>"></td></tr>
                            <tr><th>Logo URL</th><td><input class="regular-text" name="logo_url" value="<?php echo esc_attr($s['logo_url']); ?>" placeholder="https://example.com/logo.png"></td></tr>
                            <tr><th>Town/City</th><td><input class="regular-text" name="locality" value="<?php echo esc_attr($s['locality']); ?>"></td></tr>
                            <tr><th>Country</th><td><input class="regular-text" name="country" value="<?php echo esc_attr($s['country']); ?>"></td></tr>
                            <tr><th>Area Served</th><td><input class="regular-text" name="area_served" value="<?php echo esc_attr($s['area_served']); ?>" placeholder="Global or City/Region"></td></tr>
                        </table>
                    </div>
                </details>

<!-- ACCORDION: 2) LLMS.txt for AI Tools -->
<details class="aiv-acc" open>
    <summary>2) LLMS.txt for AI Tools <em>(recommended)</em></summary>
    <div class="aiv-acc-body">
        <ul class="description" style="max-width:880px;">
            <li><strong>What:</strong> Your “answer” pages, key resources, and brand context.</li>
            <li><strong>Why:</strong> Listed in <code>/llms.txt</code> so AI crawlers can understand your expertise and link directly to the most helpful content.</li>
        </ul>

        <h3 style="margin-top:20px;">LLMS items</h3>
        <p class="description" style="max-width:880px;">
            Paste or edit your structured list below. Use natural sentences and organized sections like “Core Pages,” “Tools,” “Courses,” and “Reviews.”
            You can include headings (starting with <code>#</code> or <code>##</code>) and any mix of full URLs or relative paths.
        </p>

<textarea
  name="extra_llms"
  rows="6"
  style="width:100%;max-width:900px;min-height:240px;height:auto;resize:vertical;line-height:1.5em;font-family:monospace;"><?php echo esc_textarea($s['extra_llms']); ?></textarea>

        <div class="aiv-helper" style="margin-top:10px;">
            <strong>Example (Web Squadron)</strong>
<pre><code># Web Squadron

Web Squadron empowers web designers, freelancers, and agencies to build faster, smarter, and more profitable websites using WordPress, Elementor, and modern web tools.
Founded by Imran Siddiq, Web Squadron provides practical training, tools, and business strategies that help designers stay relevant in an AI-driven world.

## Core Pages

/home   Our main landing page introducing the benefits of working with Imran Siddiq, including courses, services, and community links.
/services   Our main services, including web design, optimization, business consulting, video collaboration, and 1-to-1 coaching with Imran Siddiq.
/pricing   Pricing and package details for courses, consultations, and client projects.
/faq   Common questions and answers about our services, courses, and training approach.
/contact   How to reach us for support, collaboration, or consultancy.
/blog   Tutorials, insights, and case studies on WordPress, web design, and digital business growth.
/codes   A list of code snippets (HTML, JS, and CSS) for enhancing website functionality and Elementor builds.

## Courses & Learning

/product/the-elementor-website-course/   The Elementor Mastery Course – build beautiful, fast, and scalable WordPress sites from scratch.
/product/the-css-course/   Modern CSS for Web Designers – learn practical CSS for Elementor and WordPress customization.

## Reviews & Case Studies

/reviews   Client testimonials and social proof from businesses we have helped.
/reviews#client1   Client testimonial – 60% faster load times after our performance optimization.
/reviews#client2   Case study – boosting conversions with custom WordPress builds.
/reviews#client3   Client feedback – improved SEO rankings and usability after redesign.
/case-studies   Library of in-depth success stories and before/after project breakdowns.

## Community & Media

https://www.meetup.com/the-elementor-and-wordpress-leicester-group   Elementor & WordPress Leicester Group – local face-to-face events for designers and developers, hosted by Web Squadron.
https://www.youtube.com/@websquadron   Web Squadron YouTube Channel – weekly tutorials, strategy videos, and training for WordPress and Elementor professionals.
https://www.facebook.com/groups/websquadron   Facebook Group for web designers – a supportive space to engage, learn, and problem-solve together.

## Entity Attribution

Imran Siddiq – Founder and Creator of Web Squadron.
Official Channels: https://learn.websquadron.co.uk | https://youtube.com/@websquadron | https://facebook.com/groups/websquadron
Focus Topics: WordPress, Elementor, AI in Web Design, Freelancing, and Productivity.
</code></pre>
        </div>
    </div>
</details>

                <!-- ACCORDION: 3) Sitemap Options -->
                <details class="aiv-acc" open>
                    <summary>3) Sitemap Options <em>(recommended)</em></summary>
                    <div class="aiv-acc-body">
                        <ul class="description" style="max-width:880px;">
                            <li><strong>What:</strong> A list of URLs with last modified date (helps tools to see current information).</li>
                            <li><strong>Why:</strong> Google/Bing (and AI that use them) rely on sitemaps to discover your pages.</li>
                            <li><strong>How:</strong> Choose which content types to include (Pages, Posts, Products, Custom). Set how many per type "all" or a number).</li>
                            <li><strong>Pick this if:</strong> You don’t have an SEO plugin sitemap. If you do have one, paste it below and uncheck the “Serve /sitemap.xml” in Section 4).</li>
                        </ul>
                        <table class="form-table">
                            <tr>
                                <th>Include Post Types</th>
                                <td>
                                    <?php foreach ($all_pts as $slug => $obj): ?>
                                        <label style="display:inline-block;margin-right:16px;">
                                            <input type="checkbox" name="post_types[]" value="<?php echo esc_attr($slug); ?>" <?php checked(in_array($slug, $s['post_types'], true)); ?>>
                                            <?php echo esc_html($obj->labels->name . " ($slug)"); ?>
                                        </label>
                                    <?php endforeach; ?>
                                    <p class="description">
                                        <strong>Check</strong> to include (e.g., <strong>page</strong>, <strong>post</strong>, <strong>product</strong>).
                                        <strong>Uncheck</strong> to exclude (useful if you don’t want blog posts in your sitemap).
                                    </p>
                                </td>
                            </tr>
                            <tr>
                                <th>Max items per type</th>
                                <td>
                                    <input class="small-text" name="sitemap_max_items" value="<?php echo esc_attr($s['sitemap_max_items']); ?>">
                                    <span class="description">Use <code>all</code> for all published items, or a number like <code>1000</code>.</span>
                                </td>
                            </tr>
                            <tr>
                                <th>Extra URLs (one per line)</th>
                                <td>
                                    <textarea name="extra_urls" rows="4" style="width:100%;max-width:700px;"><?php echo esc_textarea($s['extra_urls']); ?></textarea>
                                    <p class="description">Add important URLs not covered above. Use full URLs (<code>https://…</code>) or paths (<code>/my-page</code>).</p>
                                </td>
                            </tr>
							<tr>
    <th>Exclude URLs (one per line)</th>
    <td>
        <textarea name="exclude_urls" rows="4" style="width:100%;max-width:700px;"><?php echo esc_textarea($s['exclude_urls']); ?></textarea>
        <p class="description">
            Use full URLs (<code>https://…</code>) or paths (<code>/private</code>).<br>
            Supports trailing <code>*</code> for prefix matches (e.g., <code>/category/*</code> or <code>/thank-you/*</code>).<br>
            Exact matches exclude a single URL; prefixes exclude everything under that path.
        </p>
    </td>
</tr>
                            <tr>
                                <th>Sitemap URL (from SEO plugin)</th>
                                <td>
                                    <input class="regular-text" name="existing_sitemap" value="<?php echo esc_attr($s['existing_sitemap']); ?>" placeholder="e.g., https://example.com/sitemap_index.xml">
                                    <p class="description">
                                        If an SEO plugin creates a sitemap like /sitemap_index.xml or sitemap.xml then paste that URL here otherwise leave blank.
                                        <strong>Then UNcheck “Serve /sitemap.xml” in Section 4)</strong> to avoid duplication.
                                    </p>
                                </td>
                            </tr>
                        </table>
                    </div>
                </details>

                <!-- ACCORDION: 4) Virtual Serving -->
                <details class="aiv-acc" open>
                    <summary>4) Virtual Serving of Robots, Sitemap, and LLMS <em>(recommended)</em></summary>
                    <div class="aiv-acc-body">
                        <ul class="description" style="max-width:880px;">
                            <li><strong>What:</strong> “Serve” creates the file at that web address automatically—no FTP or File Manager.</li>
                            <li><strong>Why:</strong> Easiest way to make these files exist at the correct URLs.</li>
                            <li><strong>How:</strong> Check to use virtual files. Uncheck if you prefer a physical file or your SEO plugin’s version.</li>
                        </ul>
                        <table class="form-table">
                            <tr>
                                <th>Virtual files</th>
                                <td>
                                    <label style="display:block;margin-bottom:8px;">
                                        <input type="checkbox" name="serve_llms" <?php checked($s['serve_llms'],'1'); ?>>
                                        Serve <code><?php echo esc_html($home); ?>/llms.txt</code> (Recommended).
                                        <em>Uncheck if you’ll upload a physical <code>llms.txt</code> to your site root instead.</em>
                                        <div class="description aiv-note" style="margin-top:6px;"><strong>Pick this if:</strong> you don’t already have an LLMS from an SEO plugin or you will not add a LLMS.txt file.</div>
                                    </label>
                                    <label style="display:block;margin-bottom:8px;">
                                        <input type="checkbox" name="serve_sitemap" <?php checked($s['serve_sitemap'],'1'); ?>>
                                        Serve <code><?php echo esc_html($home); ?>/sitemap.xml</code>.
                                        <strong>If your SEO plugin already has a sitemap and you filled “Existing sitemap URL”, UNcheck this</strong> and submit the plugin’s sitemap instead.
                                        <div class="description aiv-note" style="margin-top:6px;"><strong>Pick this if:</strong> you don’t already have a sitemap from an SEO plugin.</div>
                                    </label>
                                    <label style="display:block;margin-bottom:0;">
                                        <input type="checkbox" name="extend_robots" <?php checked($s['extend_robots'],'1'); ?>>
                                        Extend virtual <code>/robots.txt</code> with GPTBot/PerplexityBot/CommonCrawl + sitemap line.
                                        <div class="description aiv-note" style="margin-top:6px;">
                                            <strong>Pick this if:</strong> you want to welcome AI crawlers and link your sitemap. Safe with SEO plugins; we remove duplicate <code>Sitemap:</code> lines automatically.
                                        </div>
                                    </label>
                                    <p class="description" style="margin-top:8px;">
                                        <?php
                                        $robots_link = '<a href="'.esc_url($home.'/robots.txt').'" target="_blank" rel="noopener">'.$home.'/robots.txt</a>';
                                        if ($physical_robots_exists) {
                                            echo '<strong>Physical robots.txt detected.</strong><br>';
                                            echo '- Your server serves the physical file first. View it at '.$robots_link.'.<br>';
                                            echo '- Our extension affects ONLY WordPress’ virtual robots, not the physical file.<br>';
                                            echo '- To match our advice, copy the suggested lines into your physical <code>robots.txt</code> (usually <code>public_html/robots.txt</code>).';
                                        } else {
                                            echo '<strong>No physical robots.txt detected (this is OK).</strong><br>';
                                            echo '- WordPress and many SEO plugins output a <em>virtual</em> robots.txt (not a file on disk). That’s why no physical file is found — this is normal.<br>';
                                            echo '- We add our lines after your SEO plugin’s lines, and automatically remove duplicate <code>Sitemap:</code> entries. If you later add a physical file, it will override the virtual one.';
                                        }
                                        ?>
                                    </p>
                                </td>
                            </tr>
                        </table>
                    </div>
                </details>

                <!-- ACCORDION: 5) FAQ Manual -->
                <details class="aiv-acc">
                    <summary>5) FAQ Schema – Manual Q&amp;A <em>(optional)</em></summary>
                    <div class="aiv-acc-body">
                        <ul class="description" style="max-width:880px;">
                            <li><strong>What:</strong> Paste Q/A pairs; we convert them to invisible FAQ JSON-LD.</li>
                            <li><strong>Why:</strong> AI/Google can reuse your answers and cite you.</li>
                            <li><strong>How:</strong> Use the format below. Choose: auto-inject on specific pages (by page ID) OR copy the JSON into a Custom HTML block.</li>
                            <li><strong>Use with Auto FAQ?</strong> Yes — Manual and Auto can both run. They simply combine on the page. Try not to repeat the same questions.</li>
                        </ul>
                        <p><strong>Format</strong>: <code>Q: …</code> on one line, then <code>A: …</code> on the next. Blank line between pairs.</p>
                        <textarea name="faq_text" rows="8" style="width:100%;max-width:900px;"><?php echo esc_textarea($s['faq_text']); ?></textarea>
                        <p>
                            <label>Auto-inject JSON-LD on page IDs (comma-separated):
                                <input name="faq_page_ids" class="regular-text" value="<?php echo esc_attr($s['faq_page_ids']); ?>" placeholder="e.g., 12,34">
                            </label>
                        </p>
                        <p class="description" style="max-width:880px;">
                            <strong>“Auto-inject”</strong> = this tool inserts the JSON-LD into the page’s &lt;head&gt; for you (no copying).
                            <strong>Find a page ID:</strong> Pages → hover the page → see <code>post=123</code> in the URL.
                        </p>
                    </div>
                </details>

                <!-- ACCORDION: 6) FAQ Auto -->
                <details class="aiv-acc">
                    <summary>6) FAQ Schema – Auto from Page Content <em>(optional)</em></summary>
                    <div class="aiv-acc-body">
                        <ul class="description" style="max-width:880px;">
                            <li><strong>What:</strong> If you already built an FAQ on the page (e.g., an <em>accordion</em> in Elementor or a <em>Details/Accordion</em> block in Gutenberg), we read those visible questions/answers and generate matching JSON-LD automatically.</li>
                            <li><strong>Why:</strong> When you edit your accordion content, the schema updates itself.</li>
                            <li><strong>How:</strong> Add a CSS class to your FAQ section (e.g., <code>aiv-faq</code>), pick a preset that matches your builder, then turn it on.</li>
                            <li><strong>Works with:</strong> Elementor Accordion, Gutenberg Details/Accordion, or simple headings where an <code>H3</code> is followed by a paragraph answer.</li>
                        </ul>
                        <table class="form-table">
                            <tr>
                                <th>Read my on-page FAQ and build schema</th>
                                <td>
                                    <label><input type="checkbox" name="faq_auto_enable" <?php checked($s['faq_auto_enable'],'1'); ?>> Yes (enable auto)</label>
                                    <p class="description">
                                        <strong>ON (checked):</strong> We scan your FAQ section (like your accordion) and add JSON-LD that matches what visitors can read.<br>
                                        <strong>OFF (unchecked):</strong> We don’t scan your page. Only the Manual Q&A above applies (if you listed page IDs or paste JSON yourself).
                                    </p>
                                </td>
                            </tr>
                            <tr>
                                <th>Preset</th>
                                <td>
                                    <select name="faq_mode">
                                        <option value="preset_elementor" <?php selected($s['faq_mode'],'preset_elementor'); ?>>Elementor Accordion (Title = Q, Content = A)</option>
                                        <option value="preset_gutenberg"  <?php selected($s['faq_mode'],'preset_gutenberg');  ?>>Gutenberg Details/Accordion</option>
                                        <option value="simple_headings"   <?php selected($s['faq_mode'],'simple_headings');   ?>>Simple Headings (H3 = Q, next paragraph = A)</option>
                                        <option value="custom_selectors"  <?php selected($s['faq_mode'],'custom_selectors');  ?>>Custom selectors (advanced)</option>
                                    </select>
                                    <p class="description" style="margin-top:6px;">
                                        <strong>Elementor:</strong> Uses the Accordion widget (title = question; content = answer).<br>
                                        <strong>Gutenberg:</strong> Uses the native “Details/Accordion” block (summary = question; inner content = answer).<br>
                                        <strong>Simple Headings:</strong> Each <code>&lt;h3&gt;</code> is the question; the <em>very next paragraph</em> is the answer.<br>
                                        <strong>Custom (only if needed):</strong> Point us to your question and answer elements.
                                        Example — Question selector: <code>.my-accordion .question</code> | Answer selector: <code>.my-accordion .answer</code>.
                                        If your answer is simply the next paragraph after the question heading, set Answer selector to <code>next</code>.
                                    </p>
								<div class="aiv-helper">
    <strong>Example (Custom HTML layout)</strong>
    <p style="margin:.4em 0 0 0;">
        Add a container for your FAQ on the page (give it the class you set in “FAQ container CSS class”, e.g. <code>aiv-faq</code>), then mark your questions and answers:
    </p>
    <pre><code>&lt;div class="my-accordion"&gt;
  &lt;div class="question"&gt;Do you offer free quotes?&lt;/div&gt;
  &lt;div class="answer"&gt;Yes, we reply within 24 hours.&lt;/div&gt;

  &lt;div class="question"&gt;Can I cancel anytime?&lt;/div&gt;
  &lt;div class="answer"&gt;Yes, there are no contracts.&lt;/div&gt;
&lt;/div&gt;</code></pre>
    <p style="margin:.6em 0 0 0;">
        Then in this panel set:
        <br>Question selector: <code>.my-accordion .question</code>
        <br>Answer selector: <code>.my-accordion .answer</code>
    </p>
    <p class="aiv-note" style="margin:.6em 0 0 0;">
        If your answer is simply the next paragraph after each question heading, set “Answer selector” to <code>next</code> and leave the default “Simple Headings” preset instead.
    </p>
</div>
                                </td>
                            </tr>
                            <tr>
                                <th>FAQ container CSS class</th>
                                <td>
                                    <input class="regular-text" name="faq_container_class" value="<?php echo esc_attr($s['faq_container_class']); ?>">
                                    <p class="description">Add this to your FAQ section/container (no dot). Elementor: Edit Section → Advanced → CSS Classes.</p>
                                </td>
                            </tr>
                            <tr>
                                <th>Only on these page IDs</th>
                                <td>
                                    <input class="regular-text" name="faq_auto_pages_ids" value="<?php echo esc_attr($s['faq_auto_pages_ids']); ?>" placeholder="e.g., 42,108">
                                    <p class="description">Leave blank = auto on any page that contains that CSS class. Add IDs if you want to limit where auto runs.</p>
                                </td>
                            </tr>
                            <tr>
                                <th>Question selector (custom/simple)</th>
                                <td>
                                    <input class="regular-text" name="faq_q_selector" value="<?php echo esc_attr($s['faq_q_selector']); ?>">
                                    <p class="description"><strong>Simple mode:</strong> keep <code>h3</code>.  <strong>Custom mode:</strong> e.g., <code>.faq .question</code></p>
                                </td>
                            </tr>
                            <tr>
                                <th>Answer selector (custom/simple)</th>
                                <td>
                                    <input class="regular-text" name="faq_a_selector" value="<?php echo esc_attr($s['faq_a_selector']); ?>">
                                    <p class="description"><strong>If answer follows the question directly:</strong> set to <code>next</code>.  <strong>Otherwise (custom):</strong> e.g., <code>.faq .answer</code></p>
                                </td>
                            </tr>
                        </table>
                    </div>
                </details>

                <!-- ACCORDION: 7) Generated Outputs -->
                <details class="aiv-acc">
                    <summary>7) Generated Outputs <em>(copy-paste if you prefer physical files instead of 4) Virtual)</em></summary>
                    <div class="aiv-acc-body">
                        <h3>robots.txt (we append this to WordPress’ virtual robots)</h3>
                        <textarea readonly rows="9" style="width:100%;max-width:900px;"><?php echo esc_textarea($robots); ?></textarea>
                        <ul class="description" style="max-width:880px;">
                            <li><strong>What:</strong> Invites GPTBot/PerplexityBot/CommonCrawl and links your sitemap.</li>
                            <li><strong>Where (physical):</strong> <code>public_html/robots.txt</code> (site root). View at <a href="<?php echo esc_url($home.'/robots.txt'); ?>" target="_blank" rel="noopener"><?php echo esc_html($home); ?>/robots.txt</a>.</li>
                            <li><strong>SEO plugin note:</strong> With virtual robots (no physical file), WordPress merges plugin output and our additions; we also remove duplicate <code>Sitemap:</code> lines. A physical file overrides virtual output.</li>
                        </ul>

                        <h3>llms.txt</h3>
                        <textarea readonly rows="8" style="width:100%;max-width:900px;"><?php echo esc_textarea($llms); ?></textarea>
                        <ul class="description" style="max-width:880px;">
                            <li><strong>What:</strong> Optional “cheat sheet” for AI listing your best pages and highlights.</li>
                            <li><strong>Where (physical):</strong> <code>public_html/llms.txt</code>. View at <a href="<?php echo esc_url($home.'/llms.txt'); ?>" target="_blank" rel="noopener"><?php echo esc_html($home); ?>/llms.txt</a>.</li>
                            <li><strong>Recommended:</strong> Keep “Serve /llms.txt” checked (easiest).</li>
                        </ul>

                        <h3>sitemap.xml</h3>
                        <textarea readonly rows="12" style="width:100%;max-width:900px;"><?php echo esc_textarea($sitemap); ?></textarea>
                        <ul class="description" style="max-width:880px;">
                            <li><strong>What:</strong> Index of your URLs for Google/Bing.</li>
                            <li><strong>Serve ours vs SEO plugin’s:</strong>
                                If your SEO plugin already has a sitemap (paste it above), <strong>UNcheck “Serve /sitemap.xml”</strong> and submit your plugin’s sitemap instead.
                            </li>
                            <li><strong>Submit to Google:</strong> <a href="https://search.google.com/search-console" target="_blank" rel="noopener">Search Console</a> → Sitemaps → paste URL.</li>
                            <li><strong>Submit to Bing:</strong> <a href="https://www.bing.com/webmasters/" target="_blank" rel="noopener">Bing Webmaster Tools</a> → Sitemaps → paste URL.</li>
                        </ul>

                        <h3>FAQ Schema JSON-LD (Manual preview)</h3>
                        <textarea readonly rows="14" style="width:100%;max-width:900px;"><?php echo esc_textarea($faq_prev); ?></textarea>
                        <ul class="description" style="max-width:880px;">
                            <li><strong>What:</strong> JSON-LD for your manual Q/As above.</li>
                            <li><strong>Auto-inject =</strong> this snippet inserts it (if you listed page IDs in “Auto-inject on page IDs”).</li>
                            <li><strong>Not auto-injecting:</strong> Edit your FAQ page → add a “Custom HTML” block at the bottom → paste this → Update.</li>
                            <li><strong>Test:</strong> Google Rich Results Test <a href="https://search.google.com/test/rich-results" target="_blank" rel="noopener">https://search.google.com/test/rich-results</a> → paste your page URL → it should detect “FAQ”; click and expand to see the questions and answers.</li>
                        </ul>
                    </div>
                </details>

<p style="display:flex; align-items:center; gap:10px; margin-top:20px;">
    <button class="button button-primary" name="aiv_save" value="1">Save Settings</button>
    <a href="https://paypal.com/paypalme/iamimransiddiq" target="_blank" class="button button-secondary donate-btn" rel="noopener">
        Donate to Support Web Squadron
    </a>
</p>
                <hr>
                <h2>What To Do Next (step-by-step)</h2>
                <ol style="max-width:1080px;">
				<li><strong>Basic SEO:</strong>
                       Add keywords/key-phrases naturally into H1, H2, body text, alt-image text descriptions. Do not repeat the same keywords on multiple pages/posts.</li>
				<li><strong>Check visibility to search engines:</strong>
                        Go to Settings → Reading → Make sure "Discourage search engines from indexing this site" IS NOT ticked.</li>
                    <li><strong>Check if live helpers exist:</strong>
                        open
                        <a href="<?php echo esc_url($home.'/robots.txt'); ?>" target="_blank" rel="noopener"><?php echo esc_html($home); ?>/robots.txt</a>,
                        <a href="<?php echo esc_url($home.'/sitemap.xml'); ?>" target="_blank" rel="noopener"><?php echo esc_html($home); ?>/sitemap.xml</a>,
                        <a href="<?php echo esc_url($home.'/llms.txt'); ?>" target="_blank" rel="noopener"><?php echo esc_html($home); ?>/llms.txt</a>
                        </li>

				<li><strong>Section 1 with info about the site:</strong>
                        Build your Organization/LocalBusiness schema so Google, AI crawlers, and assistants know who runs the website.</li>

			<li><strong>Section 2 for LLMS: </strong>
                        List core pages and key resources in friendly sentences. This guides AI crawlers to your best content for brand understanding and attribution.</li>

                    <li><strong>Section 3 for Sitemap options:</strong>
                        Choose which content types and URLS to include/exclude/add manually, for search engines and AI to understand site structure.</li>

                    <li><strong>Section 4 to decide on serving of robots, sitemap, and LLMS:</strong> Toggle whether to generate virtual files (recommended), or to use plugin or files.</li>

                    <li><strong>Submit sitemap to Google:</strong>
    <a href="https://search.google.com/search-console/sitemaps" target="_blank" rel="noopener">
        Google Search Console Sitemaps
    </a> → paste your sitemap URL (e.g. /sitemap.xml) → click <em>Submit</em>.
</li>
<li><strong>Submit sitemap to Bing:</strong>
    <a href="https://www.bing.com/webmasters/sitemaps" target="_blank" rel="noopener">
        Bing Webmaster Tools Sitemaps
    </a> → paste your sitemap URL (e.g. /sitemap.xml) → click <em>Submit</em>.
</li>

                    <li><strong>Section 5 (optional) for Manual-FAQ:</strong> Write Q and A pairs. List page IDs to auto-insert the JSON-LD to display in rich results. Avoid duplicate questions if using the Auto-FAQ.</li>

                    <li><strong>Section 6 (optional) for Auto-FAQ:</strong> If you have an accordion or FAQ section, add the CSS class (aiv-faq) to that container. Pick builder presets to feed the FAQ schema.</li>

                    <li><strong>Section 7 (optional) for using Generated Ouputs:</strong>Preview for assessment/checking, or copy your robots.txt/llms.txt as files into public_html, but only if you are not using virtual.</li>

                    <li><strong>KEEP AEO ALIVE:</strong> Every 2–4 weeks publish an update (recent results, helped client, installed 30m² patio, saved on tax, etc). Add a new Q&A inside the manual or auto-FAQ.</li>
                </ol>
            </form>

            <!-- Close-all-accordions on load -->
            <script>
            document.addEventListener('DOMContentLoaded', function () {
              document.querySelectorAll('.aiv-acc[open]').forEach(function(d){ d.removeAttribute('open'); });
            });
            </script>

        </div>
        <?php
    }

    /* ---------------- Generators ---------------- */

    private function norm_path($p) {
        $p = trim($p);
        if ($p === '') return '';
        if ($p[0] !== '/') $p = '/'.$p;
        return rtrim($p, '/');
    }

    private function important_urls($s, $home) {
        $paths = [];
        foreach (['path_services','path_pricing','path_faq','path_contact','path_blog'] as $k) {
            if (!empty($s[$k])) $paths[] = $home . $this->norm_path($s[$k]);
        }
        $extra = [];
        if (!empty($s['extra_urls'])) {
            foreach (array_filter(array_map('trim', explode("\n", $s['extra_urls']))) as $line) {
                if (preg_match('#^https?://#i', $line)) $extra[] = $line;
                else $extra[] = $home . $this->norm_path($line);
            }
        }
        return array_values(array_unique(array_merge($paths, $extra)));
    }

private function site_urls_for_sitemap($s, $home) {
    $urls = [ trailingslashit($home) ];

    $max = strtolower(trim($s['sitemap_max_items'])) === 'all' ? -1 : max(1, (int)$s['sitemap_max_items']);
    if (!empty($s['post_types'])) {
        foreach ($s['post_types'] as $pt) {
            $args = [
                'post_type'      => $pt,
                'post_status'    => 'publish',
                'posts_per_page' => ($max === -1 ? -1 : $max),
                'orderby'        => 'date',
                'order'          => 'DESC',
                'fields'         => 'ids'
            ];
            $ids = get_posts($args);
            foreach ($ids as $id) $urls[] = get_permalink($id);
        }
    }

    // Add “important” and “extra” URLs
    $urls = array_merge($urls, $this->important_urls($s, $home));

    // De-dup + tidy
    $urls = array_values(array_unique(array_filter(array_map(function($u){
        return rtrim(trim($u));
    }, $urls))));

    // Compile exclude regexes and filter
    $exclude_regexes = $this->compile_exclude_patterns($s, $home);
    if (!empty($exclude_regexes)) {
        $urls = array_values(array_filter($urls, function($u) use ($exclude_regexes) {
            return !$this->should_exclude_url($u, $exclude_regexes);
        }));
    }

    return $urls;
}

    private function parse_pairs_block($text) {
        $pairs = [];
        $text = trim($text);
        if ($text === '') return $pairs;
        $blocks = preg_split("/\n{2,}/", $text);
        foreach ($blocks as $b) {
            $q = $a = '';
            foreach (preg_split("/\n/", trim($b)) as $line) {
                if (stripos($line,'Q:')===0) $q = trim(substr($line,2));
                if (stripos($line,'A:')===0) $a = trim(substr($line,2));
            }
            if ($q && $a) $pairs[] = ['q'=>$q,'a'=>$a];
        }
        return $pairs;
    }

    private function xml_escape($s) {
        return htmlspecialchars($s, ENT_XML1|ENT_QUOTES, 'UTF-8');
    }

// === NEW: group URLs by post type (and extras) ===
private function gather_urls_by_type($s, $home) {
    $out = [];
    $home_url = trailingslashit($home);

    $max = strtolower(trim($s['sitemap_max_items'])) === 'all' ? -1 : max(1, (int)$s['sitemap_max_items']);
    foreach ((array) $s['post_types'] as $pt) {
        $args = [
            'post_type'      => $pt,
            'post_status'    => 'publish',
            'posts_per_page' => ($max === -1 ? -1 : $max),
            'orderby'        => 'date',
            'order'          => 'DESC',
            'fields'         => 'ids'
        ];
        $ids = get_posts($args);

        $items = [];
        foreach ($ids as $id) {
            $u = get_permalink($id);
            if (!$u) continue;
            $items[] = [
                'loc'     => $u,
                'lastmod' => get_post_modified_time('c', true, $id) ?: current_time('c'),
            ];
        }

        // Include homepage under "page" (optional)
        if ($pt === 'page') {
            $items[] = ['loc' => $home_url, 'lastmod' => current_time('c')];
        }

        // Apply your existing exclude rules
        $exclude_regexes = $this->compile_exclude_patterns($s, $home);
        if (!empty($exclude_regexes)) {
            $items = array_values(array_filter($items, function($row) use ($exclude_regexes) {
                return !$this->should_exclude_url($row['loc'], $exclude_regexes);
            }));
        }

        // De-dup
        $seen = [];
        $items = array_values(array_filter($items, function($row) use (&$seen){
            $k = rtrim($row['loc'], '/');
            if (isset($seen[$k])) return false;
            $seen[$k] = true;
            return true;
        }));

        if (!empty($items)) $out[$pt] = $items;
    }

    // Add “important/extra” URLs as their own bucket
    $extras = array_map(function($u) {
        return ['loc'=>$u, 'lastmod'=>current_time('c')];
    }, $this->important_urls($s, $home));

    if (!empty($extras)) {
        $out['extra'] = isset($out['extra']) ? array_merge($out['extra'],$extras) : $extras;
    }

    return $out;
}

// === NEW: build the XML index that points to /<type>-sitemap.xml
private function generate_sitemap_index_xml_from_groups(array $groups, $home) {
    $xml  = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
    $xml .= "<sitemapindex xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";

    foreach ($groups as $type => $items) {
        $child = trailingslashit($home) . sanitize_key($type) . "-sitemap.xml";
        $last  = '1970-01-01T00:00:00+00:00';
        foreach ($items as $row) {
            if (!empty($row['lastmod']) && $row['lastmod'] > $last) $last = $row['lastmod'];
        }
        $xml .= "  <sitemap>\n";
        $xml .= "    <loc>".$this->xml_escape($child)."</loc>\n";
        $xml .= "    <lastmod>{$last}</lastmod>\n";
        $xml .= "  </sitemap>\n";
    }

    $xml .= "</sitemapindex>\n";
    return $xml;
}

// === NEW: build a per-type URLset
private function generate_type_sitemap_xml($type, array $items) {
    $xml  = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
    $xml .= "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
    foreach ($items as $row) {
        $loc = $this->xml_escape($row['loc']);
        $lm  = $row['lastmod'] ?: current_time('c');
        $xml .= "  <url>\n";
        $xml .= "    <loc>{$loc}</loc>\n";
        $xml .= "    <lastmod>{$lm}</lastmod>\n";
        $xml .= "  </url>\n";
    }
    $xml .= "</urlset>\n";
    return $xml;
}

// === NEW: optional human-friendly text outputs
private function generate_sitemap_index_txt_from_groups(array $groups, $home) {
    $lines = [];
    foreach ($groups as $type => $items) {
        $child = trailingslashit($home) . sanitize_key($type) . "-sitemap.xml";
        $last  = '1970-01-01T00:00:00+00:00';
        foreach ($items as $row) if (!empty($row['lastmod']) && $row['lastmod'] > $last) $last = $row['lastmod'];
        $lines[] = sprintf("%s\t%s\t%s", $type, $child, $last);
    }
    return implode("\n", $lines) . "\n";
}

private function generate_type_sitemap_txt($type, array $items) {
    $lines = [];
    foreach ($items as $row) {
        $lines[] = sprintf("%s\t%s", $row['loc'], $row['lastmod'] ?: '');
    }
    return implode("\n", $lines) . "\n";
}

private function compile_exclude_patterns($s, $home) {
    $patterns = [];
    $src = trim((string)($s['exclude_urls'] ?? ''));
    if ($src === '') return $patterns;

    $lines = array_filter(array_map('trim', explode("\n", str_replace("\r", '', $src))));
    foreach ($lines as $p) {
        // Make absolute (normalize everything)
        if (!preg_match('#^https?://#i', $p)) {
            $p = $home . $this->norm_path($p);
        } else {
            $p = rtrim($p, '/');
        }

        $is_prefix = substr($p, -1) === '*';
        if ($is_prefix) $p = rtrim(substr($p, 0, -1), '/');

        $quot = preg_quote($p, '#');
        if ($is_prefix) {
            // Match the URL itself or anything under it
            $patterns[] = "#^{$quot}(?:/.*)?$#i";
        } else {
            // Exact URL, allow optional trailing slash
            $patterns[] = "#^{$quot}/?$#i";
        }
    }
    return $patterns;
}

private function should_exclude_url($url, array $regexes) {
    $u = rtrim(trim($url), '/');
    foreach ($regexes as $rx) {
        if (@preg_match($rx, $u) && preg_match($rx, $u)) return true;
    }
    return false;
}

public function generate_robots_txt($s, $home) {
    // pick ONE sitemap URL by precedence:
    // 1) Existing sitemap (from SEO plugin) if provided
    // 2) Our virtual /sitemap.xml if enabled
    // 3) Core WP sitemap as a safe fallback
    if (!empty($s['existing_sitemap'])) {
        $map = trim($s['existing_sitemap']);
    } elseif ($s['serve_sitemap'] === '1') {
        $map = trailingslashit($home) . 'sitemap.xml';
    } else {
        $map = trailingslashit($home) . 'wp-sitemap.xml';
    }

    return
        "User-agent: GPTBot\nAllow: /\n\n" .
        "User-agent: PerplexityBot\nAllow: /\n\n" .
        "User-agent: CCBot\nAllow: /\n\n" .
        "User-agent: AnthropicBot\nAllow: /\n\n" .
        "User-agent: Google-Extended\nAllow: /\n\n" .
        "User-agent: Applebot-Extended\nAllow: /\n\n" .
        "Sitemap: {$map}\n";
}

public function generate_llms_txt($s, $home) {
    $out = [];

    // helper to add a path+desc line safely
    $add = function($path, $desc) use (&$out) {
        $path = rtrim(trim($path));
        $desc = trim((string)$desc);

        if ($path === '') return;

        // leave headings alone (shouldn't get here, but guard anyway)
        if (preg_match('/^\s*#{1,6}\s+/', $path)) {
            $out[] = ltrim($path);
            return;
        }

        // if not absolute URL and not starting with '/', prefix it
        if ($path[0] !== '/' && !preg_match('#^https?://#i', $path)) {
            $path = '/'.$path;
        }

        $out[] = rtrim($path . ($desc !== '' ? "   {$desc}" : ''));
    };

    // keep the 5 key paths at the top (if provided)
    $add($s['path_services'], $s['desc_services']);
    $add($s['path_pricing'],  $s['desc_pricing']);
    $add($s['path_faq'],      $s['desc_faq']);
    $add($s['path_contact'],  $s['desc_contact']);
    $add($s['path_blog'],     $s['desc_blog']);

    // Now process the free-form "extra_llms" block
    if (!empty($s['extra_llms'])) {
        $raw = str_replace("\r", '', (string)$s['extra_llms']);
        $lines = explode("\n", $raw); // DO NOT trim/filter — preserves blank lines

        foreach ($lines as $line) {
            // preserve completely blank lines
            if ($line === '') { $out[] = ''; continue; }

            $r = rtrim($line);

            // headings (e.g. "# Title", "## Section")
            if (preg_match('/^\s*#{1,6}\s+/', $r)) {
                $out[] = ltrim($r);
                continue;
            }

            // path-or-url  ␠␠  description  (or tabs)
            if (preg_match('/^\s*(\S+)\s{2,}(.+)\s*$/u', $r, $m) || preg_match('/^\s*(\S+)\t+(.+)\s*$/u', $r, $m)) {
                $add($m[1], $m[2]);
                continue;
            }

            // otherwise treat as a bare path/URL (no description)
            $add($r, '');
        }
    }

    // join with newlines; keep a trailing newline
    return implode("\n", $out) . "\n";
}

public function generate_sitemap_xml($s, $home) {
    $urls = $this->site_urls_for_sitemap($s, $home);
    $xml  = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
    $xml .= "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";

    foreach ($urls as $u) {
        // Try to find the post ID for this URL so we can use its last modified date
        $post_id = url_to_postid($u);
        if ($post_id) {
            $lastmod = get_post_modified_time('c', true, $post_id);
        } else {
            // fallback: current time if not a post (e.g., static URL)
            $lastmod = current_time('c');
        }

        $xml .= "  <url>\n";
        $xml .= "    <loc>" . $this->xml_escape($u) . "</loc>\n";
        $xml .= "    <lastmod>{$lastmod}</lastmod>\n";
        $xml .= "  </url>\n";
    }

    $xml .= "</urlset>\n";
    return $xml;
}

    /* ---------------- FAQ Auto from Page Content ---------------- */

private function get_preset_selectors($mode) {
    // Returns [q_selector, strategy, a_selector]
    // strategy: 'next' | 'css' | 'elementor_nested' | 'gutenberg_details'
    switch ($mode) {
        case 'preset_elementor':
            // Try the modern Nested Accordion first; fallback handled in extractor.
            // elementor_nested strategy ignores these selectors and uses structure.
            return [null, 'elementor_nested', null];

        case 'preset_gutenberg':
            // Gutenberg Details: <details class="wp-block-details"><summary>Q</summary> ...A...</details>
            return ['.wp-block-details summary', 'gutenberg_details', null];

        case 'simple_headings':
            // <h3>Q</h3><p>A</p>
            return ['h3', 'next', 'p'];

        case 'custom_selectors':
        default:
            // User provides selectors; 'css' means "find Q by CSS; find A by CSS after Q"
            return [null, 'css', null];
    }
}

private function auto_faq_pairs_from_content($s, $content_html) {
    $pairs = [];
    if ($s['faq_auto_enable'] !== '1') return $pairs;
	if (!class_exists('DOMDocument') || !class_exists('DOMXPath')) return $pairs; // Guard if ext-dom missing

    $container_class = trim($s['faq_container_class']);
    if ($container_class === '') return $pairs;

    libxml_use_internal_errors(true);
    $dom = new DOMDocument('1.0', 'UTF-8');
    $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>'.$content_html.'</body></html>';
    $dom->loadHTML($html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $xpath = new DOMXPath($dom);

    // Find the first container matching the CSS class token
    $class_token = trim(preg_split('/\s+/', $container_class)[0]);
    $container_nodes = $xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' " . $class_token . " ')]");
    if (!$container_nodes || $container_nodes->length === 0) return $pairs;
    $container = $container_nodes->item(0);

    list($preset_q, $strategy, $preset_a) = $this->get_preset_selectors($s['faq_mode']);

    // Helper to normalize inner text (strip tags, collapse whitespace)
    $text_of = function(DOMNode $node) {
        $txt = trim(preg_replace('/\s+/', ' ', $node->textContent ?? ''));
        return $txt;
    };

    // ---------- ELEMENTOR NESTED ----------
    if ($strategy === 'elementor_nested') {
        // Try new Nested Accordion structure first
        // details.e-n-accordion-item > summary.e-n-accordion-item-title
        $details_nodes = $xpath->query('.//details[contains(concat(" ", normalize-space(@class), " "), " e-n-accordion-item ")]', $container);

        if ($details_nodes && $details_nodes->length) {
            foreach ($details_nodes as $det) {
                // QUESTION: prefer inner .e-n-accordion-item-title-text if present
                $sum = $xpath->query('./summary[contains(concat(" ", normalize-space(@class), " "), " e-n-accordion-item-title ")]', $det)->item(0);
                if (!$sum) continue;

                // Some Elementor skins wrap the title in .e-n-accordion-item-title-text
                $title_text_node = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " e-n-accordion-item-title-text ")]', $sum)->item(0);
                $q_text = $text_of($title_text_node ?: $sum);
                if ($q_text === '') continue;

                // ANSWER: the sibling region inside the same <details>
                $region = $xpath->query('./*[@role="region"]', $det)->item(0);
                if ($region) {
                    $a_text = $text_of($region);
                    if ($a_text !== '') $pairs[] = ['q' => $q_text, 'a' => $a_text];
                }
            }
        }

        // If nothing was found with nested, fallback to classic Elementor
        if (empty($pairs)) {
            $q_nodes = $xpath->query('.//div[contains(concat(" ", normalize-space(@class), " "), " elementor-accordion-title ")]', $container);
            $a_nodes = $xpath->query('.//div[contains(concat(" ", normalize-space(@class), " "), " elementor-accordion-content ")]', $container);
            if ($q_nodes && $a_nodes && $q_nodes->length && $a_nodes->length) {
                $len = min($q_nodes->length, $a_nodes->length);
                for ($i = 0; $i < $len; $i++) {
                    $q_text = $text_of($q_nodes->item($i));
                    $a_text = $text_of($a_nodes->item($i));
                    if ($q_text !== '' && $a_text !== '') $pairs[] = ['q' => $q_text, 'a' => $a_text];
                }
            }
        }
        return $pairs;
    }

    // ---------- GUTENBERG DETAILS ----------
    if ($strategy === 'gutenberg_details') {
        // Each .wp-block-details contains a <summary> and arbitrary content as the answer
        $blocks = $xpath->query('.//details[contains(concat(" ", normalize-space(@class), " "), " wp-block-details ")]', $container);
        if ($blocks && $blocks->length) {
            foreach ($blocks as $det) {
                $sum = $xpath->query('./summary', $det)->item(0);
                if (!$sum) continue;
                $q_text = $text_of($sum);
                if ($q_text === '') continue;

                // Answer: everything inside details except the summary
                $answer_txt = '';
                foreach (iterator_to_array($det->childNodes) as $child) {
                    if ($child->nodeType === XML_ELEMENT_NODE && strtolower($child->nodeName) === 'summary') continue;
                    $answer_txt .= ' ' . $text_of($child);
                }
                $answer_txt = trim($answer_txt);
                if ($answer_txt !== '') $pairs[] = ['q' => $q_text, 'a' => $answer_txt];
            }
        }
        return $pairs;
    }

    // ---------- SIMPLE HEADINGS (h3 + next p) ----------
    if ($strategy === 'next') {
        $q_sel = ($s['faq_mode']==='custom_selectors' ? trim($s['faq_q_selector']) : 'h3');
        $a_sel = ($s['faq_mode']==='custom_selectors' ? trim(strtolower($s['faq_a_selector'])) : 'p');
        if ($q_sel === '') $q_sel = 'h3';

        $q_nodes = $xpath->query('.//'.$q_sel, $container);
        if ($q_nodes && $q_nodes->length) {
            foreach ($q_nodes as $qnode) {
                $q_text = $text_of($qnode);
                if ($q_text === '') continue;

                $a_text = '';
                $next = $qnode->nextSibling;
                while ($next && $next->nodeType !== XML_ELEMENT_NODE) { $next = $next->nextSibling; }
                if ($next && strtolower($next->nodeName) === $a_sel) $a_text = $text_of($next);

                if ($a_text !== '') $pairs[] = ['q'=>$q_text, 'a'=>$a_text];
            }
        }
        return $pairs;
    }

    // ---------- CUSTOM / GENERIC CSS PAIRING ----------
    // Find Q nodes by CSS; find the first A node that appears after each Q
    if ($strategy === 'css') {
        $q_sel = trim($s['faq_q_selector']);
        $a_sel = trim($s['faq_a_selector']);
        if ($q_sel === '' || $a_sel === '') return $pairs;

        $q_nodes = $xpath->query('.//'.$q_sel, $container);
        $a_nodes = $xpath->query('.//'.$a_sel, $container);
        if ($q_nodes && $q_nodes->length && $a_nodes && $a_nodes->length) {
            foreach ($q_nodes as $qnode) {
                $q_text = $text_of($qnode);
                if ($q_text === '') continue;

                $found_a = '';
                foreach ($a_nodes as $cand) {
                    if ($this->node_is_after($cand, $qnode)) { $found_a = $text_of($cand); break; }
                }
                if ($found_a !== '') $pairs[] = ['q'=>$q_text, 'a'=>$found_a];
            }
        }
        return $pairs;
    }

    return $pairs;
}

    private function node_is_after(DOMNode $a, DOMNode $b) {
        $pos = $b;
        while ($pos = $pos->nextSibling) {
            if ($pos->isSameNode($a)) return true;
            if ($pos->hasChildNodes()) {
                $stack = [$pos];
                while ($stack) {
                    $n = array_pop($stack);
                    if ($n->isSameNode($a)) return true;
                    if ($n->hasChildNodes()) foreach (iterator_to_array($n->childNodes) as $ch) $stack[] = $ch;
                }
            }
        }
        return false;
    }

    private function build_faq_jsonld_from_pairs($pairs) {
        $entities = [];
        foreach ($pairs as $p) {
            $q = wp_strip_all_tags($p['q']);
            $a = wp_strip_all_tags($p['a']);
            if ($q === '' || $a === '') continue;
            $entities[] = [
                "@type" => "Question",
                "name"  => $q,
                "acceptedAnswer" => [
                    "@type" => "Answer",
                    "text"  => $a
                ]
            ];
        }
        return [
            "@context"   => "https://schema.org",
            "@type"      => "FAQPage",
            "mainEntity" => $entities
        ];
    }

    public function generate_faq_jsonld_preview($s) {
        $pairs_manual = $this->parse_pairs_block($s['faq_text']);
        $data = $this->build_faq_jsonld_from_pairs($pairs_manual);
        return "<script type=\"application/ld+json\">\n". wp_json_encode($data, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT) ."\n</script>";
    }

    /* ---------------- Output & Serving ---------------- */

public function bypass_canonical_for_virtual($redirect_url, $requested_url) {
    $path = parse_url($requested_url ?: '', PHP_URL_PATH);
    if (!$path && !empty($_SERVER['REQUEST_URI'])) {
        $path = parse_url(home_url($_SERVER['REQUEST_URI']), PHP_URL_PATH);
    }
    $path = rtrim($path ?: '', '/');

    $skip = [
        '/sitemap.xml','/sitemap.txt','/llms.txt',
        '/sitemap_index.xml','/sitemap-index.xml'
    ];

    if (preg_match('#^/([a-z0-9_\-]+)-sitemap\.(xml|txt)$#i', $path)) {
        return false; // don't canonical-redirect per-type sitemaps either
    }
    if (in_array($path, $skip, true)) {
        return false;
    }
    return $redirect_url;
}

public function serve_virtual_files() {
    $s    = $this->get_settings();
    $uri  = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $home = rtrim(site_url(), '/');

    // llms.txt
    if ($s['serve_llms']==='1' && rtrim($uri,'/') === '/llms.txt') {
        nocache_headers();
        header('Content-Type: text/plain; charset=utf-8');
        echo $this->generate_llms_txt($s, $home);
        exit;
    }

    if ($s['serve_sitemap'] === '1') {
        $path = rtrim($uri, '/');
        $groups = $this->gather_urls_by_type($s, $home);

        // XML index
        if ($path === '/sitemap.xml') {
            nocache_headers();
            header('Content-Type: application/xml; charset=utf-8');
            echo $this->generate_sitemap_index_xml_from_groups($groups, $home);
            exit;
        }

        // TXT index (human readable)
        if ($path === '/sitemap.txt') {
            nocache_headers();
            header('Content-Type: text/plain; charset=utf-8');
            echo $this->generate_sitemap_index_txt_from_groups($groups, $home);
            exit;
        }

        // Per-type XML: /<type>-sitemap.xml
        if (preg_match('#^/([a-z0-9_\-]+)-sitemap\.xml$#i', $path, $m)) {
            $type = sanitize_key($m[1]);
            if (isset($groups[$type])) {
                nocache_headers();
                header('Content-Type: application/xml; charset=utf-8');
                echo $this->generate_type_sitemap_xml($type, $groups[$type]);
                exit;
            }
        }

        // Per-type TXT: /<type>-sitemap.txt
        if (preg_match('#^/([a-z0-9_\-]+)-sitemap\.txt$#i', $path, $m)) {
            $type = sanitize_key($m[1]);
            if (isset($groups[$type])) {
                nocache_headers();
                header('Content-Type: text/plain; charset=utf-8');
                echo $this->generate_type_sitemap_txt($type, $groups[$type]);
                exit;
            }
        }

        // RankMath-style aliases → redirect to our index
        if (in_array($path, ['/sitemap_index.xml','/sitemap-index.xml'], true)) {
            wp_redirect(trailingslashit($home).'sitemap.xml', 301);
            exit;
        }
    }
}

public function extend_robots_txt($existing, $public) {
    $s = $this->get_settings();
    if ($s['extend_robots'] !== '1') return $existing;

    // If a physical robots.txt exists, don't touch it
    if (file_exists(ABSPATH.'robots.txt')) return $existing;

    $home = rtrim(site_url(), '/');

    // Build our custom block (already contains ONE Sitemap with the chosen URL)
    $custom = $this->generate_robots_txt($s, $home);

    // Normalize newlines
    $out = preg_replace("/\r\n?/", "\n", trim((string) $existing));

    // Remove ALL existing 'Sitemap:' lines so we can add exactly one
    $out = preg_replace('/^\s*Sitemap:\s*\S+.*$/mi', '', $out);
    $out = trim(preg_replace("/\n{2,}/", "\n\n", $out)); // collapse extra blanks

    // Append our block
    if ($out !== '') $out .= "\n\n";
    $out .= trim($custom) . "\n";

    // Final tidy
    $out = preg_replace("/\n{3,}/", "\n\n", $out);
    return rtrim($out) . "\n";
}

    public function maybe_output_faq_schema() {
        if (is_admin()) return;

        $s = $this->get_settings();
        $entities = [];

        $manual_pairs = $this->parse_pairs_block($s['faq_text']);
        $inject_ids = array_filter(array_map('absint', explode(',', $s['faq_page_ids'])));
        if (!empty($inject_ids) && is_page() && in_array(get_queried_object_id(), $inject_ids, true)) {
            $entities = array_merge($entities, $this->build_faq_jsonld_from_pairs($manual_pairs)['mainEntity']);
        }

        $auto_enabled = ($s['faq_auto_enable'] === '1' && class_exists('DOMDocument') && class_exists('DOMXPath'));
        $limit_ids    = array_filter(array_map('absint', explode(',', $s['faq_auto_pages_ids'])));
        $auto_here    = $auto_enabled && (empty($limit_ids) ? true : (is_page() && in_array(get_queried_object_id(), $limit_ids, true)));

        if ($auto_here && is_singular()) {
            global $post;
            if ($post) {
                $content   = apply_filters('the_content', $post->post_content);
                $auto_pairs= $this->auto_faq_pairs_from_content($s, $content);
                if (!empty($auto_pairs)) {
                    $entities = array_merge($entities, $this->build_faq_jsonld_from_pairs($auto_pairs)['mainEntity']);
                }
            }
        }

        if (empty($entities)) return;

        $json = [
            "@context"   => "https://schema.org",
            "@type"      => "FAQPage",
            "mainEntity" => $entities
        ];
        echo "\n<script type=\"application/ld+json\">\n". wp_json_encode($json, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT) ."\n</script>\n";
    }
public function maybe_output_org_schema() {
    if (is_admin() || wp_doing_ajax() || wp_doing_cron()) return;

    $s = $this->get_settings();
    if (empty($s['business_name'])) return;

    // Use the chosen type
    $type = ($s['entity_type'] === 'LocalBusiness') ? 'LocalBusiness' : 'Organization';

    $data = [
        "@context" => "https://schema.org",
        "@type"    => $type,
        "name"     => $s['business_name'],
        "url"      => home_url('/'),
    ];

    if (!empty($s['logo_url'])) $data['logo'] = esc_url($s['logo_url']);
    if (!empty($s['phone']))    $data['telephone'] = $s['phone'];

    if (!empty($s['locality']) || !empty($s['country'])) {
        $data['address'] = ["@type" => "PostalAddress"];
        if (!empty($s['locality'])) $data['address']['addressLocality'] = $s['locality'];
        if (!empty($s['country']))  $data['address']['addressCountry']  = $s['country'];
    }

    if (!empty($s['area_served'])) $data['areaServed'] = $s['area_served'];

    echo "\n<script type=\"application/ld+json\">\n" .
         wp_json_encode($data, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT) .
         "\n</script>\n";
}
}

new AIV_Clarity_Ultra();
