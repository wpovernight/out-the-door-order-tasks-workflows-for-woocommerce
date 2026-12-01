import { readCss, ruleBody } from './css';

const css = readCss('task-manager.css');
const root = '#wpo-otd-order-manager';
const disabledRowAction = `${root} .task-templates-row .task-templates-actions > li > button[aria-disabled="true"]`;

/**
 * A selector's specificity as [ids, classes and attributes], enough to
 * compare these selectors, which have no pseudo-classes.
 *
 * @param selector The selector.
 */
const specificity = (selector: string): [number, number] => [
	(selector.match(/#/g) ?? []).length,
	(selector.match(/\.|\[/g) ?? []).length,
];

/**
 * The declarations of every rule for the templates preview, one per line.
 */
const templateDeclarations = (): string[] =>
	Array.from(
		css.replace(/\/\*[\s\S]*?\*\//g, '').matchAll(/([^{}]+)\{([^}]*)\}/g)
	)
		.filter(
			([, selector]) =>
				selector.includes('.task-templates') ||
				selector.includes('.templates-view')
		)
		.flatMap(([, , body]) =>
			body
				.split(';')
				.map((line) => line.trim())
				.filter(Boolean)
		);

describe('task templates preview styles', () => {
	it('pads the view like the Archive view', () => {
		expect(
			ruleBody(css, `${root} .task-manager-tab .view.templates-view`)
		).toBe(ruleBody(css, `${root} .task-manager-tab .view.archive-view`));
	});

	it('splits the rows with a light rule', () => {
		expect(
			ruleBody(css, `${root} .task-templates-row + .task-templates-row`)
		).toBe('border-top: 1px solid var(--wpo-otd-border-light);');
	});

	it("draws the drag handle with core's icon, as a mask", () => {
		const body = ruleBody(css, `${root} .task-templates-handle`);

		expect(body).toContain('mask-image: var(--wpo-otd-icon-drag-handle);');
		expect(body).toContain(
			'-webkit-mask-image: var(--wpo-otd-icon-drag-handle);'
		);
		expect(body).toContain('color: var(--wpo-otd-text-gray-light);');
	});

	it("gives the disabled row actions the Automations preview's disabled cursor", () => {
		const automationsDisabled = ruleBody(
			readCss('order-manager.css'),
			`${root} .automations-rule-toggle:disabled, ${root} .automations-rule-toggle[aria-disabled="true"]`
		);
		const coreDisabled = ruleBody(
			readCss('common.css'),
			'.wpo-button:disabled, .wpo-button[aria-disabled="true"]'
		);

		expect(automationsDisabled).toBe('cursor: not-allowed;');
		expect(coreDisabled).toBe(automationsDisabled);
		expect(
			ruleBody(css, `${disabledRowAction}, ${disabledRowAction}:hover`)
		).toContain(automationsDisabled);
	});

	it('keeps the disabled row actions at their resting background on hover', () => {
		const wpoButton = ruleBody(readCss('common.css'), '.wpo-button');

		expect(wpoButton).toContain('background: transparent;');
		expect(
			ruleBody(css, `${disabledRowAction}, ${disabledRowAction}:hover`)
		).toContain('background-color: transparent;');
	});

	it('outranks any rule for disabled row actions in general', () => {
		const [ids, classes] = specificity(disabledRowAction);
		const [generalIds, generalClasses] = specificity(
			`${root} .wpo-otd-row-actions > li > button[aria-disabled="true"]`
		);

		expect(ids).toBe(generalIds);
		expect(classes).toBeGreaterThan(generalClasses);
	});

	it('takes every colour and radius from core tokens', () => {
		const declarations = templateDeclarations();

		expect(declarations.length).toBeGreaterThan(20);
		expect(
			declarations.filter((line) =>
				/#[0-9a-f]{3,8}\b|rgba?\(/i.test(line)
			)
		).toEqual([]);
		expect(
			declarations.filter(
				(line) =>
					line.startsWith('border-radius') &&
					!/var\(--wpo-otd-radius-[a-z]+\)$/.test(line)
			)
		).toEqual([]);
	});
});
