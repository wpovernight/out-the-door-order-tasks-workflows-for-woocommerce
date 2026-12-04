import React, { useEffect, useMemo, useRef, useState } from 'react';
import { FieldOption } from '@sdk/types/task';
import { useOnClickOutside } from '@sdk/hooks/useOnClickOutside';
import { getColorStyle } from '@sdk/utils/colorUtils';

interface DropdownProps {
	placeholder: string;
	options: FieldOption[];
	id?: string;
	className?: string;
	name?: string;
	selected?: FieldOption;
	onChange?: (option: FieldOption) => void;
	/**
	 * Offers a first choice of no option, with this label, for a field that
	 * may be left unset; none is offered without it.
	 */
	emptyLabel?: string;
	/** Called when the choice of no option is picked. */
	onClear?: () => void;
	/** Ids of the help or error text that describes the field. */
	describedBy?: string;
}

export const FieldOptionDropdown: React.FC<DropdownProps> = ({
	placeholder = 'Select',
	options,
	className,
	name,
	id,
	selected,
	onChange,
	emptyLabel,
	onClear,
	describedBy,
}) => {
	const containerRef = useRef<HTMLDivElement>(null);
	const triggerButtonRef = useRef<HTMLButtonElement>(null);

	const [open, setOpen] = useState<boolean>(false);
	const [selectedOption, setSelectedOption] = useState<FieldOption | null>(
		selected ?? null
	);

	useEffect(() => {
		setSelectedOption(selected || null);
	}, [selected]);

	const toggleOpen = () => setOpen((prev) => !prev);

	useOnClickOutside(containerRef, () => setOpen(false));

	const selectedStyle = useMemo(
		() => (selectedOption ? getColorStyle(selectedOption.color) : {}),
		[selectedOption]
	);

	const handleSelect = (option: FieldOption) => {
		onChange?.(option);
		setOpen(false);
		setSelectedOption(option);
		triggerButtonRef.current?.focus();
	};

	const handleClear = () => {
		onClear?.();
		setOpen(false);
		setSelectedOption(null);
		triggerButtonRef.current?.focus();
	};

	const handleButtonKeyDown = (e: React.KeyboardEvent) => {
		if (e.key === 'Escape' && open) {
			setOpen(false);
		}

		if ((e.key === 'Enter' || e.key === ' ') && !open) {
			e.preventDefault();
			setOpen(true);
		}

		if (open && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
			e.preventDefault();
			const firstButton = containerRef.current?.querySelector(
				'ul li button'
			) as HTMLButtonElement | null;
			firstButton?.focus();
		}
	};

	const handleOptionKeyDown = (e: React.KeyboardEvent<HTMLButtonElement>) => {
		if (e.key === 'Escape') {
			setOpen(false);
		}

		if (e.key === 'ArrowDown') {
			e.preventDefault();
			const next =
				e.currentTarget.parentElement?.nextElementSibling?.querySelector(
					'button'
				);
			if (next) {
				next.focus();
			} else {
				const first = containerRef.current?.querySelector(
					'ul li:first-child button'
				) as HTMLButtonElement | null;
				first?.focus();
			}
		}

		if (e.key === 'ArrowUp') {
			e.preventDefault();
			const prevButton =
				e.currentTarget.parentElement?.previousElementSibling?.querySelector(
					'button'
				) as HTMLButtonElement | null;

			if (prevButton) {
				prevButton.focus();
			} else {
				const lastButton = containerRef.current?.querySelector(
					'ul li:last-child button'
				) as HTMLButtonElement | null;
				lastButton?.focus();
			}
		}
	};

	return (
		<div
			ref={containerRef}
			className="wpo-otd-field-option-dropdown-container"
		>
			{name && selectedOption && (
				<input type="hidden" name={name} value={selectedOption.id} />
			)}
			<button
				ref={triggerButtonRef}
				type="button"
				id={id}
				className={[className, open && 'open']
					.filter(Boolean)
					.join(' ')}
				onClick={toggleOpen}
				onKeyDown={handleButtonKeyDown}
				aria-describedby={describedBy}
			>
				<span className="wpo-otd-tag" style={selectedStyle}>
					{selectedOption ? selectedOption.label : placeholder}
				</span>
			</button>
			{open && (
				<ul
					className="wpo-action-menu"
					id={id ? `${id}-options` : undefined}
				>
					{undefined !== emptyLabel && (
						<li>
							<button
								type="button"
								onClick={handleClear}
								onKeyDown={handleOptionKeyDown}
							>
								<span className="wpo-otd-tag">
									{emptyLabel}
								</span>
							</button>
						</li>
					)}
					{options.map((option) => (
						<li key={option.id}>
							<button
								type="button"
								onClick={() => handleSelect(option)}
								onKeyDown={handleOptionKeyDown}
							>
								<span
									className="wpo-otd-tag"
									style={getColorStyle(option.color)}
								>
									{option.label}
								</span>
							</button>
						</li>
					))}
				</ul>
			)}
		</div>
	);
};
