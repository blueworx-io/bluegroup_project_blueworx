/**
 * Naming each SureCart subscription, and showing clients what each is for.
 *
 * A client can hold several subscriptions to different products bought on
 * different dates (3 hosting and 4 email, say), and nothing said which website
 * or mailbox each one was for. These specs are written from the three people
 * involved: the BlueWorx admin who names them, the client who reads them, and
 * Forge, which asks for a name through the blueworx_subscription_name filter.
 *
 * SureCart is not installed in the test WordPress, so a fixture answers the
 * plugin's blueworx_subscriptions_raw filter with rows shaped as SureCart's API
 * shapes them, and maps each test user to a SureCart customer id. Everything
 * else — reading the rows, scoping them to the signed-in client, the screen,
 * the dashboard panel — is the plugin's own code.
 */

import { test, expect, login, cacheBust, isPlaceholder, baseURL } from './helpers.js';
import { installLabsStandIn, removeLabsStandIn, labsView, LABS_DASHBOARD } from './labs-stand-in.js';
import { existsSync, mkdirSync, writeFileSync, rmSync } from 'node:fs';
import { join } from 'node:path';

const WP_ROOT = process.env.WP_TEST_ROOT || join(process.cwd(), '.wp-test', 'wp');
const MU_DIR = join(WP_ROOT, 'wp-content', 'mu-plugins');
const FIXTURE = join(MU_DIR, 'bw-test-subscriptions.php');
const canInstallFixture = existsSync(join(WP_ROOT, 'wp-settings.php'));

const SCREEN = '/wp-admin/options-general.php?page=blueworx-subscription-names';

// Noon UTC, so the renewal date reads the same in any site timezone.
const noon = (y, m, d) => Date.UTC(y, m - 1, d, 12) / 1000;

const ROWS = [
  {
    id: 'sub-aaaa-hosting',
    status: 'active',
    customer: { id: 'cus_A', name: 'Steve Hempstock', email: 'steve@example.invalid' },
    price: {
      amount: 24000,
      currency: 'gbp',
      recurring_interval: 'year',
      recurring_interval_count: 1,
      product: { name: 'Hosting & Plugin Suite' },
    },
    current_period_end_at: noon(2027, 3, 1),
  },
  {
    id: 'sub-aaaa-email-1',
    status: 'active',
    customer: { id: 'cus_A', name: 'Steve Hempstock', email: 'steve@example.invalid' },
    price: {
      amount: 500,
      currency: 'gbp',
      recurring_interval: 'month',
      recurring_interval_count: 1,
      product: { name: 'Business Email' },
    },
    current_period_end_at: noon(2027, 1, 15),
  },
  {
    id: 'sub-aaaa-email-2',
    status: 'trialing',
    customer: { id: 'cus_A', name: 'Steve Hempstock', email: 'steve@example.invalid' },
    price: {
      amount: 500,
      currency: 'gbp',
      recurring_interval: 'month',
      recurring_interval_count: 1,
      product: { name: 'Business Email' },
    },
    current_period_end_at: noon(2027, 2, 10),
  },
  {
    id: 'sub-aaaa-old',
    status: 'canceled',
    customer: { id: 'cus_A', name: 'Steve Hempstock', email: 'steve@example.invalid' },
    price: {
      amount: 900,
      currency: 'gbp',
      recurring_interval: 'month',
      recurring_interval_count: 1,
      product: { name: 'Old Retired Product' },
    },
    current_period_end_at: noon(2026, 5, 1),
  },
  {
    id: 'sub-bbbb-hosting',
    status: 'active',
    quantity: 3,
    cancel_at_period_end: true,
    customer: { id: 'cus_B', name: 'Other Person', email: 'other@example.invalid' },
    price: {
      amount: 12000,
      currency: 'gbp',
      recurring_interval: 'year',
      recurring_interval_count: 1,
      product: { name: 'Other Hosting Plan' },
    },
    current_period_end_at: noon(2027, 6, 1),
  },
  {
    id: 'sub-bbbb-yen',
    status: 'active',
    live_mode: false,
    ad_hoc_amount: 7000,
    customer: { id: 'cus_B', name: 'Other Person', email: 'other@example.invalid' },
    price: {
      amount: 5000,
      currency: 'jpy',
      recurring_interval: 'month',
      recurring_interval_count: 1,
      product: { name: 'Tokyo Email' },
    },
    current_period_end_at: noon(2027, 7, 1),
  },
];

const FIXTURE_PLUGIN = `<?php
/**
 * Test fixture for tests/subscription-names.spec.js. Stands in for SureCart's
 * API, makes three clients, signs them in, and answers the name filter the way
 * Forge would. Removed after the run; only ever exists inside the disposable
 * local WordPress the tests create.
 */

add_filter( 'blueworx_subscriptions_raw', function () {
	// Every row, whoever is asking: scoping to the client is the plugin's job.
	return json_decode( '${JSON.stringify(ROWS).replace(/\\/g, '\\\\').replace(/'/g, "\\'")}', true );
} );

add_filter( 'blueworx_subscription_names_per_page', function ( $per_page ) {
	return isset( $_GET['bw_per_page'] ) ? (int) $_GET['bw_per_page'] : $per_page;
} );

add_filter( 'blueworx_subscriptions_customer_ids', function ( $ids, $user_id ) {
	$customer = get_user_meta( $user_id, 'bw_test_customer', true );
	return $customer ? array( $customer ) : array();
}, 10, 2 );

add_action( 'init', function () {
	if ( ! isset( $_GET['bw_subs'] ) ) {
		return;
	}

	$action = sanitize_text_field( wp_unslash( $_GET['bw_subs'] ) );
	$users  = array(
		'a' => array( 'bw-fixture-sub-a@example.invalid', 'cus_A' ),
		'b' => array( 'bw-fixture-sub-b@example.invalid', 'cus_B' ),
		'c' => array( 'bw-fixture-sub-c@example.invalid', '' ),
	);

	switch ( $action ) {
		case 'in':
			$who  = isset( $_GET['who'] ) ? sanitize_key( wp_unslash( $_GET['who'] ) ) : 'a';
			$spec = $users[ $who ];
			$user = get_user_by( 'email', $spec[0] );
			if ( ! $user ) {
				$id   = wp_create_user( $spec[0], wp_generate_password( 20 ), $spec[0] );
				$user = get_user_by( 'id', $id );
			}
			$user->set_role( 'subscriber' );
			update_user_meta( $user->ID, 'bw_test_customer', $spec[1] );
			wp_set_current_user( $user->ID );
			wp_set_auth_cookie( $user->ID );
			wp_send_json( array( 'ok' => true ) );
			break;

		case 'name':
			$id = isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '';
			wp_send_json( array( 'name' => apply_filters( 'blueworx_subscription_name', '', $id ) ) );
			break;

		case 'raw':
			// A value written straight to the option, as an old or imported one might be.
			$names = get_option( 'blueworx_subscription_names', array() );
			$names[ sanitize_text_field( wp_unslash( $_GET['id'] ) ) ] = wp_unslash( $_GET['name'] );
			update_option( 'blueworx_subscription_names', $names );
			wp_send_json( array( 'ok' => true ) );
			break;

		case 'reset':
			delete_option( 'blueworx_subscription_names' );
			wp_send_json( array( 'ok' => true ) );
			break;

		case 'cleanup':
			delete_option( 'blueworx_subscription_names' );
			require_once ABSPATH . 'wp-admin/includes/user.php';
			foreach ( $users as $spec ) {
				$user = get_user_by( 'email', $spec[0] );
				if ( $user ) {
					wp_delete_user( $user->ID );
				}
			}
			wp_send_json( array( 'ok' => true ) );
			break;
	}
} );
`;

test.beforeAll(() => {
  if (isPlaceholder || !canInstallFixture) {
    return;
  }
  mkdirSync(MU_DIR, { recursive: true });
  writeFileSync(FIXTURE, FIXTURE_PLUGIN);
  installLabsStandIn();
});

test.afterAll(async ({ playwright }) => {
  if (!isPlaceholder && canInstallFixture) {
    const request = await playwright.request.newContext({ baseURL });
    await request.get('/?bw_subs=cleanup').catch(() => {});
    await removeLabsStandIn(request);
    await request.dispose();
  }

  if (existsSync(FIXTURE)) {
    rmSync(FIXTURE);
  }
});

const skipUnlessLocal = () => {
  test.skip(isPlaceholder, 'No real WordPress target configured (placeholder base URL).');
  test.skip(!canInstallFixture, 'Needs the local WordPress harness.');
};

/** Drives the fixture. */
async function fixture(page, action, extra = '') {
  const response = await page.request.get(`/?bw_subs=${action}${extra}`);
  expect(response.ok(), `fixture action "${action}" failed`).toBe(true);
  return response.json();
}

/** Types a name into one row of the admin screen and saves. */
async function nameOnScreen(page, id, name) {
  await page.fill(`input[name="names[${id}]"]`, name);
  await page.click('button[type="submit"]');
  await expect(page.locator('.bw-notice')).toContainText('Names saved');
}

test.describe('The admin screen', () => {
  test.beforeEach(async ({ page }) => {
    skipUnlessLocal();
    await fixture(page, 'reset');
    await login(page);
    await page.goto(SCREEN);
  });

  test('lists every subscription with client, product, price and renewal date', async ({
    page,
  }) => {
    await expect(page.locator('tr[data-subscription]')).toHaveCount(6);

    const hosting = page.locator('tr[data-subscription="sub-aaaa-hosting"]');
    await expect(hosting).toContainText('Steve Hempstock');
    await expect(hosting).toContainText('Hosting & Plugin Suite');
    await expect(hosting).toContainText('£240.00');
    await expect(hosting).toContainText('yearly');
    await expect(hosting).toContainText('March 1, 2027');

    // Other clients' subscriptions are here too: this screen is for us.
    await expect(page.locator('tr[data-subscription="sub-bbbb-hosting"]')).toContainText(
      'Other Person'
    );
  });

  // A yen has no pence: 5000 is 5,000 yen, not 50.00.
  test('a price is written with its own decimals', async ({ page }) => {
    await expect(page.locator('tr[data-subscription="sub-bbbb-yen"]')).toContainText('JPY 7,000');
    await expect(page.locator('tr[data-subscription="sub-bbbb-yen"]')).not.toContainText('50.00');
  });

  // 3 at £120 is £360; a plan set to cancel ends rather than renews.
  test('a price counts how many there are, and a cancelling plan says when it ends', async ({ page }) => {
    const row = page.locator('tr[data-subscription="sub-bbbb-hosting"]');
    await expect(row).toContainText('£360.00');
    await expect(row).toContainText('Ends June 1, 2027');
  });

  test('a cancelled plan shows no renewal date', async ({ page }) => {
    const renews = page.locator('tr[data-subscription="sub-aaaa-old"] td').nth(3);
    await expect(renews).toHaveText('—');
  });

  test('a test purchase is marked as one, and a chosen amount is used', async ({ page }) => {
    const row = page.locator('tr[data-subscription="sub-bbbb-yen"]');
    await expect(row.locator('.bw-badge', { hasText: 'Test' })).toHaveCount(1);
    await expect(row).toContainText('JPY 7,000');
    await expect(
      page.locator('tr[data-subscription="sub-bbbb-hosting"] .bw-badge', { hasText: 'Test' })
    ).toHaveCount(0);
  });

  // Every row is a field and PHP drops fields past max_input_vars, so the
  // action and nonce come first and a page holds a limited number of rows.
  test('the nonce and action come before every name field', async ({ page }) => {
    const order = await page.evaluate(() => {
      const form = document.querySelector('form.bw-page__body');
      const all = [...form.querySelectorAll('input')].map((el) => el.name);
      return {
        action: all.indexOf('action'),
        nonce: all.indexOf('_wpnonce'),
        firstName: all.findIndex((n) => n.startsWith('names[')),
      };
    });
    expect(order.action).toBeGreaterThanOrEqual(0);
    expect(order.nonce).toBeGreaterThanOrEqual(0);
    expect(order.action).toBeLessThan(order.firstName);
    expect(order.nonce).toBeLessThan(order.firstName);
  });

  test('a long list is split into pages that can each be named and saved', async ({ page }) => {
    await page.goto(`${SCREEN}&bw_per_page=2&paged=3`);
    await expect(page.locator('tr[data-subscription]')).toHaveCount(2);
    await expect(page.locator('.bw-pager')).toContainText('Page 3 of 3');
    await expect(page.locator('.bw-pager a[rel="prev"]')).toBeVisible();
    await expect(page.locator('.bw-pager a[rel="next"]')).toHaveCount(0);

    await page.fill('input[name="names[sub-aaaa-hosting]"]', 'comsquash.club');
    await page.click('button[type="submit"]');
    await expect(page.locator('.bw-notice')).toContainText('Names saved');
    expect((await fixture(page, 'name', '&id=sub-aaaa-hosting')).name).toBe('comsquash.club');
  });

  test('a name can be set, kept, and changed', async ({ page }) => {
    await nameOnScreen(page, 'sub-aaaa-hosting', 'comsquash.club');
    await expect(page.locator('input[name="names[sub-aaaa-hosting]"]')).toHaveValue(
      'comsquash.club'
    );

    await page.reload();
    await expect(page.locator('input[name="names[sub-aaaa-hosting]"]')).toHaveValue(
      'comsquash.club'
    );

    await nameOnScreen(page, 'sub-aaaa-hosting', 'comsquash.co.uk');
    await expect(page.locator('input[name="names[sub-aaaa-hosting]"]')).toHaveValue(
      'comsquash.co.uk'
    );
  });

  test('a client with several subscriptions can have a name for each', async ({ page }) => {
    await page.fill('input[name="names[sub-aaaa-hosting]"]', 'comsquash.club');
    await page.fill('input[name="names[sub-aaaa-email-1]"]', 'Email: steve@comsquash.club');
    await page.fill('input[name="names[sub-aaaa-email-2]"]', 'Email: info@comsquash.club');
    await page.click('button[type="submit"]');
    await expect(page.locator('.bw-notice')).toContainText('Names saved');

    for (const [id, name] of [
      ['sub-aaaa-hosting', 'comsquash.club'],
      ['sub-aaaa-email-1', 'Email: steve@comsquash.club'],
      ['sub-aaaa-email-2', 'Email: info@comsquash.club'],
    ]) {
      await expect(page.locator(`input[name="names[${id}]"]`)).toHaveValue(name);
    }
  });

  test('emptying a name takes it away', async ({ page }) => {
    await nameOnScreen(page, 'sub-aaaa-hosting', 'comsquash.club');
    await nameOnScreen(page, 'sub-aaaa-hosting', '');

    expect((await fixture(page, 'name', '&id=sub-aaaa-hosting')).name).toBe('');
  });

  test('a name is plain text: tags are taken out', async ({ page }) => {
    await nameOnScreen(page, 'sub-aaaa-hosting', '<script>alert(1)</script>comsquash.club');

    const { name } = await fixture(page, 'name', '&id=sub-aaaa-hosting');
    expect(name).not.toContain('<');
    expect(name).toContain('comsquash.club');
  });
});

test.describe('Who can change a name', () => {
  test.beforeEach(() => skipUnlessLocal());

  test('a client cannot open the screen or save a name', async ({ page }) => {
    await fixture(page, 'reset');
    await fixture(page, 'in', '&who=a');

    const screen = await page.request.get(SCREEN, { maxRedirects: 0 });
    expect(screen.ok()).toBe(false);

    const save = await page.request.post('/wp-admin/admin-post.php', {
      form: { action: 'blueworx_save_subscription_names', 'names[sub-aaaa-hosting]': 'hijacked' },
    });
    expect(save.ok()).toBe(false);

    expect((await fixture(page, 'name', '&id=sub-aaaa-hosting')).name).toBe('');
  });

  test('a save without a valid nonce is refused, even from an administrator', async ({
    page,
  }) => {
    await fixture(page, 'reset');
    await login(page);

    const save = await page.request.post('/wp-admin/admin-post.php', {
      form: {
        action: 'blueworx_save_subscription_names',
        _wpnonce: 'nonsense',
        'names[sub-aaaa-hosting]': 'forged',
      },
    });
    expect(save.status()).toBe(403);

    expect((await fixture(page, 'name', '&id=sub-aaaa-hosting')).name).toBe('');
  });
});

test.describe('The filter Forge asks', () => {
  test.beforeEach(async ({ page }) => {
    skipUnlessLocal();
    await fixture(page, 'reset');
  });

  test('returns the saved name', async ({ page }) => {
    await login(page);
    await page.goto(SCREEN);
    await nameOnScreen(page, 'sub-aaaa-hosting', 'comsquash.club');

    const answer = await page.request.get('/?bw_subs=name&id=sub-aaaa-hosting');
    expect((await answer.json()).name).toBe('comsquash.club');
  });

  test('returns an empty string when there is no name', async ({ page }) => {
    expect((await fixture(page, 'name', '&id=sub-aaaa-hosting')).name).toBe('');
    expect((await fixture(page, 'name', '&id=never-heard-of-it')).name).toBe('');
  });
});

test.describe('The client dashboard', () => {
  test.beforeEach(async ({ page }) => {
    skipUnlessLocal();
    await fixture(page, 'reset');

    // Name two of Steve\'s three live subscriptions; leave the third unnamed.
    await login(page);
    await page.goto(SCREEN);
    await page.fill('input[name="names[sub-aaaa-hosting]"]', 'comsquash.club');
    await page.fill('input[name="names[sub-aaaa-email-1]"]', 'Email: steve@comsquash.club');
    await page.fill('input[name="names[sub-bbbb-hosting]"]', 'otherclub.example');
    await page.click('button[type="submit"]');
    await expect(page.locator('.bw-notice')).toContainText('Names saved');
    await page.context().clearCookies();
  });

  test('a client sees each of their subscriptions with its name and renewal date', async ({
    page,
  }) => {
    await fixture(page, 'in', '&who=a');
    await page.goto(cacheBust(labsView('plans')));

    const panel = page.locator('[data-panel="plans"] .blueworx-subs');
    await expect(panel.locator('[data-subscription]')).toHaveCount(3);

    const hosting = panel.locator('[data-subscription="sub-aaaa-hosting"]');
    await expect(hosting.locator('.blueworx-subs__name')).toHaveText('comsquash.club');
    await expect(hosting.locator('.blueworx-subs__product')).toHaveText('Hosting & Plugin Suite');
    await expect(hosting.locator('.blueworx-subs__price')).toContainText('£240.00');
    await expect(hosting.locator('.blueworx-subs__renews')).toContainText('March 1, 2027');

    const email = panel.locator('[data-subscription="sub-aaaa-email-1"]');
    await expect(email.locator('.blueworx-subs__name')).toHaveText('Email: steve@comsquash.club');
    await expect(email.locator('.blueworx-subs__renews')).toContainText('January 15, 2027');
  });

  test('a subscription with no name shows the product only', async ({ page }) => {
    await fixture(page, 'in', '&who=a');
    await page.goto(cacheBust(labsView('plans')));

    const unnamed = page.locator('[data-panel="plans"] [data-subscription="sub-aaaa-email-2"]');
    await expect(unnamed).toBeVisible();
    await expect(unnamed.locator('.blueworx-subs__name')).toHaveCount(0);
    await expect(unnamed.locator('.blueworx-subs__product')).toHaveText('Business Email');
    await expect(unnamed.locator('.blueworx-subs__renews')).toContainText('February 10, 2027');
  });

  test('a cancelled subscription is not listed', async ({ page }) => {
    await fixture(page, 'in', '&who=a');
    await page.goto(cacheBust(labsView('plans')));

    await expect(page.locator('[data-subscription="sub-aaaa-old"]')).toHaveCount(0);
    await expect(page.locator('body')).not.toContainText('Old Retired Product');
  });

  test('the phone\'s Billing panel carries it too', async ({ page }) => {
    await fixture(page, 'in', '&who=a');
    await page.goto(cacheBust(LABS_DASHBOARD));

    await expect(
      page.locator('[data-panel="billing"] .blueworx-subs [data-subscription]')
    ).toHaveCount(3);
  });

  test('another client sees only their own, and never the first client\'s', async ({ page }) => {
    await fixture(page, 'in', '&who=b');
    await page.goto(cacheBust(labsView('plans')));

    const plans = page.locator('[data-panel="plans"]');
    await expect(plans.locator('[data-subscription]')).toHaveCount(2);
    await expect(
      plans.locator('[data-subscription="sub-bbbb-hosting"] .blueworx-subs__name')
    ).toHaveText('otherclub.example');

    // Their cancelling plan ends, and their test purchase is marked.
    await expect(
      plans.locator('[data-subscription="sub-bbbb-hosting"] .blueworx-subs__renews')
    ).toContainText('Ends June 1, 2027');
    await expect(
      plans.locator('[data-subscription="sub-bbbb-yen"] .blueworx-subs__test')
    ).toHaveText('Test');

    const html = await page.content();
    for (const secret of ['comsquash.club', 'Steve Hempstock', 'sub-aaaa', 'Email: steve']) {
      expect(html, secret).not.toContain(secret);
    }
  });

  test('a client with no SureCart customer sees nothing, not everybody\'s', async ({ page }) => {
    await fixture(page, 'in', '&who=c');
    await page.goto(cacheBust(labsView('plans')));

    await expect(page.locator('[data-subscription]')).toHaveCount(0);
    const html = await page.content();
    expect(html).not.toContain('comsquash.club');
    expect(html).not.toContain('Business Email');
  });

  test('a signed-out visitor sees nothing', async ({ page }) => {
    await page.goto(cacheBust(labsView('plans')));

    await expect(page.locator('.blueworx-subs')).toHaveCount(0);
    expect(await page.content()).not.toContain('comsquash.club');
  });

  test('a name is printed as text, never as markup', async ({ page }) => {
    const bad = 'a & b "quoted" <i>x</i>';
    await fixture(page, 'raw', `&id=sub-aaaa-email-2&name=${encodeURIComponent(bad)}`);
    await fixture(page, 'in', '&who=a');
    await page.goto(cacheBust(labsView('plans')));

    const item = page.locator('[data-panel="plans"] [data-subscription="sub-aaaa-email-2"]');
    await expect(item.locator('.blueworx-subs__name')).toHaveText(bad);
    await expect(item.locator('i')).toHaveCount(0);
  });
});
