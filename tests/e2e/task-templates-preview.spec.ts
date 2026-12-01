import { expect, ORDER_MANAGER_URL, test } from './fixtures';

const EXAMPLES = [
	{ name: 'Standard Embroidery Job', details: 'Medium · Not started' },
	{ name: 'Rush T-Shirt Order', details: 'High · In progress' },
	{ name: 'Holiday Promo Setup', details: 'Low · Backlog' },
];

test("the Task Manager's Templates tab previews task templates and Pro", async ({
	page,
}, testInfo) => {
	await page.goto(`${ORDER_MANAGER_URL}#/task-manager/kanban`);

	// An active add-on may take over the tab; the preview is what core shows without one.
	await page.evaluate(() => {
		const { hooks } = (
			window as unknown as {
				wp: { hooks: { removeAllFilters: (name: string) => void } };
			}
		).wp;
		hooks.removeAllFilters('wpo_otd.task_templates_view');
		hooks.removeAllFilters('wpo_otd.task_templates_show_upsell');
	});

	const tabs = page.locator('#view-tabs');
	await expect(tabs.getByRole('button')).toHaveText([
		'Board',
		'Calendar',
		'Archive',
		'Templates',
	]);
	await tabs.getByRole('button', { name: 'Templates' }).click();

	await expect(page).toHaveURL(/#\/task-manager\/templates$/);
	await expect(tabs.locator('li.active')).toHaveText('Templates');
	await expect(
		page.getByRole('heading', {
			name: 'Task templates',
			exact: true,
			level: 3,
		})
	).toBeVisible();
	await expect(
		page.getByText(
			'Templates fill in a new task for you. Use them for jobs you repeat.'
		)
	).toBeVisible();
	await expect(page.getByRole('searchbox', { name: 'Search' })).toHaveCount(
		0
	);

	const rows = page.locator('.task-templates-list > li');
	await expect(rows).toHaveCount(3);
	for (const [index, { name, details }] of EXAMPLES.entries()) {
		const row = rows.nth(index);
		await expect(row.locator('.task-templates-name')).toHaveText(
			new RegExp(`^${name}\\s*Example$`)
		);
		await expect(row.locator('.task-templates-details')).toHaveText(
			details
		);
	}

	const row = rows.first();
	const handle = row.locator('.task-templates-handle');
	expect(await handle.boundingBox()).toMatchObject({ width: 20, height: 20 });
	expect(
		await handle.evaluate(
			(element) =>
				getComputedStyle(element).maskImage ||
				getComputedStyle(element).webkitMaskImage
		)
	).toContain('data:image/svg+xml');

	// Core's row action buttons draw their icons; a wrapper between the list item and the button would lose them.
	for (const button of [
		row.getByRole('button', { name: /^Edit / }),
		row.getByRole('button', { name: /^Delete / }),
	]) {
		await expect(button).toHaveAttribute('aria-disabled', 'true');
		expect(
			await button.evaluate((element) => {
				const before = getComputedStyle(element, '::before');
				return before.maskImage || before.webkitMaskImage;
			})
		).toContain('data:image/svg+xml');
	}

	const add = page.getByRole('button', { name: 'Add template' });
	await expect(add).toHaveAttribute('aria-disabled', 'true');
	await add.hover();
	await expect(
		page.getByRole('tooltip', { name: 'Available in Pro' })
	).toBeVisible();

	await expect(
		page.getByRole('heading', { name: /^Task templates\s*Pro$/ })
	).toBeVisible();
	await expect(
		page.getByRole('link', { name: /See what's in Pro - \$99\/year/ })
	).toBeVisible();

	await page.mouse.move(0, 0);
	await page.screenshot({
		path: testInfo.outputPath('task-templates-tab.png'),
		fullPage: true,
	});
});
