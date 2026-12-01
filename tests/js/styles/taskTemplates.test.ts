import { readCss, ruleBody } from './css';

const css = readCss('task-manager.css');
const root = '#wpo-otd-order-manager';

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
