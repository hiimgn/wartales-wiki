import React, { useCallback, useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { validFieldProps, withLabel, GenericInput } from 'quickbuilder';

/**
 * Mirrors Rewrite::structure_root_mismatch(): the literal path a structure puts
 * before its first %tag% when it does not start with the root, else null. A
 * structure starting with a tag or a slash gets the root prepended on save.
 */
const rootMismatch = (structure, root) => {
    structure = String(structure || '').trim();
    root = String(root || '').replace(/^\/+|\/+$/g, '');
    if (!structure || !root || structure[0] === '/' || structure[0] === '%') return null;
    const literal = structure.split('%')[0].replace(/^\/+|\/+$/g, '');
    if (!literal) return null;
    const rootParts = root.toLowerCase().split('/');
    const literalParts = literal.toLowerCase().split('/');
    return rootParts.every((part, i) => literalParts[i] === part) ? null : literal;
};

/**
 * Inline warning under the field, before the save is refused (#149). Only when
 * the built-in docs page supplies the root; a custom docs page's slug is not
 * known here, and the server checks that case.
 */
const RootSlugHint = ({ value, values }) => {
    const builtin = values?.builtin_doc_page;
    if (builtin === false || builtin === 0 || builtin === '0' || builtin === '') return null;
    const root = String(values?.docs_slug || 'docs').replace(/^\/+|\/+$/g, '');
    if (null === rootMismatch(value, root)) return null;
    const tags = String(value).includes('%') ? String(value).slice(String(value).indexOf('%')) : '';
    return (
        <p className="betterdocs-permalink-root-error" role="alert" style={{ color: '#d63638', margin: '8px 0 0' }}>
            {sprintf(
                /* translators: 1: BetterDocs Root Slug, 2: a corrected permalink. */
                __('Must start with the BetterDocs Root Slug "%1$s". Use "%2$s" instead, or this setting will not save.', 'betterdocs'),
                root,
                `${root}/${tags}`
            )}
        </p>
    );
};

const PermalinkStracture = (props) => {
    const validProps = validFieldProps(
        props,
        ['is_pro', 'visible', 'trigger', 'copyOnClick', 'disable', 'parentIndex', 'context', 'badge', 'popup', 'tags']
    );
    const handleChange = useCallback(
        (event) => validProps.onChange(event, { popup: props?.popup, isPro: !!props.is_pro }),
        [validProps?.value]
    );

    if (props.tags) {
        let tags = Object.values(props.tags);

        if (!Boolean(props?.context?.is_pro_active) || !props?.context?.values?.multiple_kb) {
            tags = tags.filter(item => item.value !== '%knowledge_base%');
        }

        let valueArray = props.value.length > 0 ? props.value.split('/') : [];

        const inputRef = React.useRef(null);
        const clicked = (tag, isActive) => {
            const input = inputRef.current;
            const start = input?.selectionStart ?? 0;

            if (isActive && valueArray.find(item => item === tag.value) != undefined) {
                valueArray = valueArray.filter(item => item !== tag.value);
            }

            let valueString = valueArray.join('/');

            if (!isActive) {
                let nextPointer = valueString.indexOf('/', start);

                if (nextPointer !== -1) {
                    let before = valueString.slice(0, nextPointer);
                    let after = valueString.slice(nextPointer);
                    valueString = `${before}${!before.endsWith('/')?'/':''}${tag.value}${after}`;
                } else {
                    valueString = `${valueString}${!valueString.endsWith('/')?'/':''}${tag.value}`;
                }
            }

            handleChange({
                target: {
                    type: 'button',
                    name: props.name,
                    value: valueString
                }
            });
        };

        return <>
            {React.createElement("input", { ...validProps, onChange: handleChange, ref: inputRef, type: "text" })}
            <div className="wprf-tags-wrapper">
                {
                    tags.map((tag, index) => {
                        let isActive = valueArray.includes(tag.value);

                        return (
                            <React.Fragment key={index}>
                                <span
                                    className={`button button-secondary ${isActive ? 'active' : ''}`}
                                    title={tag.label}
                                    onClick={(e) => clicked(tag, isActive)}
                                >{tag.value}</span>
                            </React.Fragment>
                        );
                    })
                }
            </div>
            <RootSlugHint value={props.value} values={props?.context?.values} />
        </>
    }


    return <>
        {React.createElement('input', {
            ...validProps, onChange: handleChange
        })}
        <RootSlugHint value={props.value} values={props?.context?.values} />
    </>
}

export const GenericPermalinkStracture = React.memo(PermalinkStracture);
export default withLabel(React.memo(PermalinkStracture));
