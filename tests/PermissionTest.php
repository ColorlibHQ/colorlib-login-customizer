<?php
/**
 * Tests for who may change what: free-form CSS and the All In One WP
 * Security compatibility fix.
 *
 * @package Colorlib_Login_Customizer
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * Just enough of WP_Error for a validate callback.
	 */
	class WP_Error {
		/**
		 * Error codes.
		 *
		 * @var array
		 */
		public $codes = array();

		/**
		 * @param string $code    Error code.
		 * @param string $message Message.
		 * @return void
		 */
		public function add( $code, $message ): void {
			$this->codes[] = $code;
		}
	}
}

if ( ! class_exists( 'WP_Customize_Control' ) ) {
	/**
	 * Keeps the arguments a control was created with.
	 */
	class WP_Customize_Control {
		/**
		 * Control ID.
		 *
		 * @var string
		 */
		public $id;

		/**
		 * Control arguments.
		 *
		 * @var array
		 */
		public $args;

		/**
		 * @param object $manager Manager.
		 * @param string $id      Control ID.
		 * @param array  $args    Arguments.
		 */
		public function __construct( $manager, $id, $args = array() ) {
			$this->id   = $id;
			$this->args = $args;
		}
	}

	// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound
	class WP_Customize_Image_Control extends WP_Customize_Control {}
	class WP_Customize_Color_Control extends WP_Customize_Control {}
	class WP_Customize_Code_Editor_Control extends WP_Customize_Control {}
	// phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound
}

if ( ! class_exists( 'AIO_WP_Security' ) ) {
	/**
	 * The one method of All In One WP Security that the fix detaches.
	 */
	class AIO_WP_Security {
		/**
		 * @return void
		 */
		public function aiowps_wp_loaded_handler(): void {}
	}
}

/**
 * @covers Colorlib_Login_Customizer_Customizer
 * @covers Colorlib_Login_Customizer_Settings::sanitize_imported_options
 * @covers Colorlib_Login_Customizer::clc_aio_wp_security_comp_fix
 */
class PermissionTest extends TestCase {

	private const SETTING = 'clc-options[custom-css]';

	private const OWN_CSS = '.login h1{color:red}';

	/**
	 * Load the plugin classes once.
	 */
	public static function setUpBeforeClass(): void {
		$dir = dirname( __DIR__ ) . '/includes/';

		require_once $dir . 'class-colorlib-login-customizer.php';
		require_once $dir . 'lib/class-colorlib-login-customizer-settings.php';
		require_once $dir . 'lib/class-colorlib-login-customizer-customizer.php';

		foreach ( glob( $dir . 'lib/controls/class-*.php' ) as $file ) {
			require_once $file;
		}
	}

	/**
	 * Reset shim state before each test.
	 */
	protected function setUp(): void {
		clc_test_reset();
	}

	/**
	 * The plugin singleton.
	 *
	 * @return Colorlib_Login_Customizer
	 */
	private function plugin(): Colorlib_Login_Customizer {
		return Colorlib_Login_Customizer::instance( dirname( __DIR__ ) . '/colorlib-login-customizer.php', '2.3.0' );
	}

	/**
	 * Register the plugin's settings against a recording manager.
	 *
	 * @param array $draft Changeset data, as WP_Customize_Manager::changeset_data() returns it.
	 * @return object
	 */
	private function manager( array $draft = array() ): object {
		$manager = new class( $draft ) {
			/**
			 * Registered settings, by ID.
			 *
			 * @var array
			 */
			public $settings = array();

			/**
			 * Registered controls, by ID.
			 *
			 * @var array
			 */
			public $controls = array();

			/**
			 * Changeset data.
			 *
			 * @var array
			 */
			private $draft;

			/**
			 * @param array $draft Changeset data.
			 */
			public function __construct( array $draft ) {
				$this->draft = $draft;
			}

			/**
			 * @param string $id   Setting ID.
			 * @param array  $args Arguments.
			 */
			public function add_setting( $id, $args = array() ): void {
				$this->settings[ $id ] = $args;
			}

			/**
			 * @param string|object $id   Control or its ID.
			 * @param array         $args Arguments.
			 */
			public function add_control( $id, $args = array() ): void {
				$this->controls[ is_object( $id ) ? $id->id : $id ] = is_object( $id ) ? $id->args : $args;
			}

			/**
			 * @return array
			 */
			public function changeset_data(): array {
				return $this->draft;
			}

			/**
			 * Panels, sections and control types are not under test.
			 *
			 * @param string $name Method.
			 * @param array  $args Arguments.
			 */
			public function __call( $name, $args ): void {}
		};

		new Colorlib_Login_Customizer_Customizer( $this->plugin(), $manager );

		return $manager;
	}

	/**
	 * Whether saving this CSS through the Customizer would succeed, decided
	 * the way core does: the setting's capability, then its validate callback.
	 *
	 * @param string $css   Submitted CSS.
	 * @param array  $draft Changeset data.
	 * @return bool
	 */
	private function can_save( string $css, array $draft = array() ): bool {
		$manager = $this->manager( $draft );
		$args    = $manager->settings[ self::SETTING ];

		if ( ! current_user_can( $args['capability'] ?? 'edit_theme_options' ) ) {
			return false;
		}

		if ( ! isset( $args['validate_callback'] ) ) {
			return true;
		}

		$setting  = (object) array(
			'id'      => self::SETTING,
			'manager' => $manager,
		);
		$validity = call_user_func( $args['validate_callback'], new WP_Error(), $css, $setting );

		return array() === $validity->codes;
	}

	/**
	 * The current user, user 1, may use the Customizer but not edit CSS, like
	 * a site administrator on multisite.
	 *
	 * @return void
	 */
	private function deny_css(): void {
		$GLOBALS['clc_test_denied'][1] = array( 'edit_css', 'unfiltered_html' );
	}

	/**
	 * The custom CSS of every built-in template.
	 *
	 * @return array<string, string>
	 */
	private function template_css(): array {
		$css = array();

		foreach ( $this->manager()->controls['clc-options[templates]']['choices'] as $name => $template ) {
			if ( isset( $template['options']['custom-css'] ) ) {
				$css[ $name ] = $template['options']['custom-css'];
			}
		}

		return $css;
	}

	/**
	 * Free-form CSS needs core's edit_css capability.
	 */
	public function test_free_form_css_needs_edit_css(): void {
		$this->assertTrue( $this->can_save( self::OWN_CSS ) );

		$this->deny_css();
		$this->assertFalse( $this->can_save( self::OWN_CSS ) );
	}

	/**
	 * A template's CSS with anything added to it is free-form CSS.
	 */
	public function test_extended_template_css_is_refused(): void {
		$css = $this->template_css()['template-05'];

		$this->deny_css();
		$this->assertTrue( $this->can_save( $css ) );
		$this->assertFalse( $this->can_save( $css . self::OWN_CSS ) );
	}

	/**
	 * The CSS editor itself needs edit_css, and nothing else does.
	 */
	public function test_only_the_css_editor_needs_edit_css(): void {
		$with_capability = array_filter(
			$this->manager()->controls,
			static function ( $args ) {
				return isset( $args['capability'] );
			}
		);

		$this->assertSame( array( self::SETTING ), array_keys( $with_capability ) );
		$this->assertSame( 'edit_css', $with_capability[ self::SETTING ]['capability'] );
	}

	/**
	 * Every template still works without edit_css, and so does going back to
	 * the default one, which empties the field.
	 */
	public function test_templates_work_without_edit_css(): void {
		$templates = $this->template_css();
		$this->assertGreaterThanOrEqual( 9, count( $templates ) );

		$this->deny_css();

		foreach ( $templates as $name => $css ) {
			$this->assertTrue( $this->can_save( $css ), $name );
		}
	}

	/**
	 * The Customizer may send the saved CSS back; that changes nothing.
	 */
	public function test_saved_css_may_be_sent_back(): void {
		update_option( 'clc-options', array( 'custom-css' => self::OWN_CSS ) );
		$this->deny_css();

		$this->assertTrue( $this->can_save( self::OWN_CSS ) );
		$this->assertFalse( $this->can_save( self::OWN_CSS . 'a{color:red}' ) );
	}

	/**
	 * Publishing a draft sends its values again: CSS a super admin put there
	 * stays, CSS from somebody without the capability does not pass.
	 */
	public function test_draft_css_is_judged_by_its_author(): void {
		$this->deny_css();
		$GLOBALS['clc_test_denied'][3] = array( 'edit_css' );

		$draft = static function ( int $author ): array {
			return array(
				self::SETTING => array(
					'value'   => self::OWN_CSS,
					'user_id' => $author,
				),
			);
		};

		$this->assertTrue( $this->can_save( self::OWN_CSS, $draft( 2 ) ) );
		$this->assertFalse( $this->can_save( self::OWN_CSS . 'a{color:red}', $draft( 2 ) ) );
		$this->assertFalse( $this->can_save( self::OWN_CSS, $draft( 3 ) ) );
	}

	/**
	 * Import a settings file that holds this CSS.
	 *
	 * @param string $css Custom CSS in the file.
	 * @return array
	 */
	private function import( string $css ): array {
		return Colorlib_Login_Customizer_Settings::instance( $this->plugin() )->sanitize_imported_options(
			array(
				'custom-css' => $css,
				'form-width' => '400',
			)
		);
	}

	/**
	 * An import follows the same rule, and keeps the CSS the site has.
	 */
	public function test_import_needs_edit_css_for_free_form_css(): void {
		$template = $this->template_css()['template-05'];
		update_option( 'clc-options', array( 'custom-css' => '.saved{color:blue}' ) );

		$this->assertSame( self::OWN_CSS, $this->import( self::OWN_CSS )['custom-css'] );

		$this->deny_css();

		$clean = $this->import( self::OWN_CSS );
		$this->assertSame( '.saved{color:blue}', $clean['custom-css'] );
		$this->assertSame( 400, $clean['form-width'] );
		$this->assertSame( clc_sanitize_css( $template ), $this->import( $template )['custom-css'] );
		$this->assertSame( '', $this->import( '' )['custom-css'] );

		update_option( 'clc-options', array() );
		$this->assertSame( '', $this->import( self::OWN_CSS )['custom-css'] );
	}

	/**
	 * Core starts a preview for logged-out visitors with a shared draft link.
	 * The renamed login page has to stay in force for them.
	 */
	public function test_renamed_login_page_stays_hidden_without_customizer_access(): void {
		global $aio_wp_security;

		$aio_wp_security = new AIO_WP_Security();
		$handler         = array( $aio_wp_security, 'aiowps_wp_loaded_handler' );

		$GLOBALS['clc_test_preview'] = true;
		add_action( 'wp_loaded', $handler );

		$GLOBALS['clc_test_denied'][1] = array( 'edit_theme_options' );
		$this->plugin()->clc_aio_wp_security_comp_fix();
		$this->assertTrue( has_action( 'wp_loaded', $handler ) );
		$this->assertFalse( has_filter( 'option_aio_wp_security_configs' ) );

		$GLOBALS['clc_test_denied'] = array();
		$this->plugin()->clc_aio_wp_security_comp_fix();
		$this->assertFalse( has_action( 'wp_loaded', $handler ) );
		$this->assertTrue( has_filter( 'option_aio_wp_security_configs' ) );
	}
}
