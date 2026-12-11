import React, { useRef, useEffect } from "react";
import { __ } from "@wordpress/i18n";
import { decodeEntities } from "@wordpress/html-entities";
import { ReactComponent as EditGlyph } from "../../faq-builder/assets/images/edit.svg";
import { ReactComponent as TrashGlyph } from "../../faq-builder/assets/images/delete.svg";

// The FAQ Builder's edit icon, so every list screen's edit button matches.
// A filled glyph: .bd-dc-icon-fill keeps its fill in the outline-only
// .bd-dc-row-action buttons (doc-categories/_tree-table.scss).
const EditIcon = () => <EditGlyph className="bd-dc-icon-fill" aria-hidden="true" />;

// Delete glyph shared with the AI Chatbot Logs row actions, so the control
// reads the same in every admin table. Drawn on a 24 viewBox at 16px
// (effective stroke ~1.33px) rather than the 13px/1.3 glyphs beside it.
// The FAQ Builder's delete icon (an outline trash), to match its rows.
const TrashIcon = () => <TrashGlyph width="16" height="16" aria-hidden="true" />;

const TagRow = ({
    tag,
    isSelected,
    isHighlighted,
    onSelect,
    onEdit,
    onDelete,
    quickEditId,
    quickEditProps,
}) => {
    const rowRef = useRef(null);

    // Bring a freshly created tag into view after the list jumps to its page.
    useEffect(() => {
        if (isHighlighted && rowRef.current) {
            rowRef.current.scrollIntoView({ block: "nearest", behavior: "smooth" });
        }
    }, [isHighlighted]);

    return (
        <>
        <div
            ref={rowRef}
            className={[
                "bd-dc-row",
                "bd-dt-row",
                isSelected ? "bd-dc-row--selected" : "",
                isHighlighted ? "bd-dc-row--highlight" : "",
            ].filter(Boolean).join(" ")}
        >
            <input
                type="checkbox"
                className="bd-dc-checkbox"
                checked={isSelected}
                onChange={() => onSelect(tag.id)}
                aria-label={__("Select", "betterdocs")}
            />

            <div className="bd-dc-cell-name">
                <span className="bd-dc-name">{decodeEntities(tag.name)}</span>
                <div className="bd-dc-meta-row">
                    {tag.slug && <span className="bd-dc-slug-badge">/{tag.slug}</span>}
                </div>
                <span className={`bd-dc-desc${!tag.description ? " bd-dc-desc--empty" : ""}`}>
                    {tag.description
                        ? decodeEntities(tag.description)
                        : __("No description", "betterdocs")}
                </span>
            </div>

            <div className="bd-dc-cell-count">
                <span className="bd-dc-count-badge">{tag.count}</span>
            </div>

            <div className="bd-dc-cell-actions">
                <button
                    type="button"
                    className="bd-dc-row-action bd-dc-row-action-icon"
                    onClick={() => onEdit(tag)}
                    title={__("Edit", "betterdocs")}
                    aria-label={__("Edit tag", "betterdocs")}
                >
                    <EditIcon />
                </button>
                <button
                    type="button"
                    className="bd-dc-row-action bd-dc-row-action-icon bd-dc-row-action-delete"
                    onClick={() => onDelete(tag)}
                    title={__("Delete", "betterdocs")}
                    aria-label={__("Delete tag", "betterdocs")}
                >
                    <TrashIcon />
                </button>
            </div>
        </div>

        {quickEditId === tag.id && quickEditProps && (
            <div className="bd-dc-quick-edit-wrap">
                {/* QuickEditPanel preserved for potential future use */}
            </div>
        )}
        </>
    );
};

export default TagRow;
