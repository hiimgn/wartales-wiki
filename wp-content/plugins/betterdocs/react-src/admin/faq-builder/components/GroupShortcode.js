import React, { useEffect, useRef, useState } from "react";
import { __, sprintf } from "@wordpress/i18n";
import { toast } from "react-toastify";
import { IconCheck, IconCopy } from "../../mcp/components/Icons";

const PRODUCT_TAXONOMY = "betterdocs_product_faq_category";

/**
 * The shortcode that renders one FAQ Group, split in two: the tag (and, for a
 * Product FAQ group, its `faq_taxonomy` attribute) and the `groups="ID"]` tail.
 * The pill shortens only the first part, so the group ID always stays visible.
 */
export const groupShortcodeParts = (termId, taxonomy) => {
    const id = parseInt(termId, 10);
    if (!id) {
        return null;
    }
    const head =
        taxonomy === PRODUCT_TAXONOMY
            ? `[betterdocs_faq_list_modern faq_taxonomy="${PRODUCT_TAXONOMY}" `
            : "[betterdocs_faq_list_modern ";
    return { head, tail: `groups="${id}"]` };
};

/**
 * Copy text to the clipboard. The async Clipboard API only exists in secure
 * contexts, so plain-HTTP admins (common on local and intranet sites) fall back
 * to a hidden textarea and execCommand. Resolves true when the copy happened.
 */
export const copyText = (text) => {
    const fallback = () => {
        const el = document.createElement("textarea");
        el.value = text;
        el.setAttribute("readonly", "");
        el.style.position = "fixed";
        el.style.top = "0";
        el.style.opacity = "0";
        document.body.appendChild(el);
        el.select();
        let ok = false;
        try {
            ok = document.execCommand("copy");
        } catch (e) {
            ok = false;
        }
        document.body.removeChild(el);
        return ok;
    };

    if (window.isSecureContext && window.navigator.clipboard?.writeText) {
        return window.navigator.clipboard.writeText(text).then(
            () => true,
            () => fallback()
        );
    }
    return Promise.resolve(fallback());
};

/**
 * Shortcode field shown last in the FAQ Group edit modal (General and
 * WooCommerce tabs): the group's shortcode and a Copy segment.
 */
const GroupShortcode = ({ termId, taxonomy }) => {
    const [copied, setCopied] = useState(false);
    const timer = useRef(null);

    useEffect(() => () => window.clearTimeout(timer.current), []);

    const parts = groupShortcodeParts(termId, taxonomy);
    if (!parts) {
        return null;
    }
    const shortcode = parts.head + parts.tail;

    const onCopy = (event) => {
        // The pill sits inside the group form: never submit it.
        event.preventDefault();
        event.stopPropagation();
        copyText(shortcode).then((ok) => {
            if (!ok) {
                toast.error(
                    __("Couldn't copy the shortcode. Please copy it manually.", "betterdocs")
                );
                return;
            }
            toast.success(__("Shortcode copied to clipboard.", "betterdocs"));
            setCopied(true);
            window.clearTimeout(timer.current);
            timer.current = window.setTimeout(() => setCopied(false), 2000);
        });
    };

    return (
        <button
            type="button"
            className={`bd-faq-ctg-shortcode${copied ? " is-copied" : ""}`}
            onClick={onCopy}
            title={shortcode}
            aria-label={sprintf(
                /* translators: %s: the FAQ Group's shortcode. */
                __("Copy shortcode %s", "betterdocs"),
                shortcode
            )}
        >
            <code className="bd-faq-ctg-shortcode__code" dir="ltr">
                <span className="bd-faq-ctg-shortcode__head">{parts.head}</span>
                <span className="bd-faq-ctg-shortcode__tail">{parts.tail}</span>
            </code>
            <span className="bd-faq-ctg-shortcode__copy" aria-live="polite">
                {copied ? <IconCheck /> : <IconCopy />}
                <span className="bd-faq-ctg-shortcode__label">
                    {copied ? __("Copied", "betterdocs") : __("Copy", "betterdocs")}
                </span>
            </span>
        </button>
    );
};

export default GroupShortcode;
