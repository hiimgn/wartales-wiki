/**
 * Give each wizard step button its own id.
 *
 * quickbuilder's stepped navigation renders every Back/Next/Start button as a
 * field named "step-button", and its Button field uses the name as the element
 * id. All steps stay mounted, so the page carried several elements with
 * id="step-button": invalid HTML that confuses accessibility tools, browser
 * extensions and test automation (#316). The id is set inside the library
 * (pinned in package-lock), so it is corrected here, once per mounted button:
 * a renamed button no longer matches, and React leaves the attribute alone
 * while the button stays mounted.
 *
 * @param {HTMLElement} root Quick Setup container.
 * @return {MutationObserver|null}
 */
const SHARED_ID = "step-button";

let counter = 0;

const renameStepButtons = (root) => {
    root.querySelectorAll(`[id="${SHARED_ID}"]`).forEach((button) => {
        const wrapper = button.closest('[class*="wprf-step-btn-"]');
        const role = (wrapper?.className.match(/wprf-step-btn-(\w+)/) || [])[1] || "button";
        counter += 1;
        button.id = `betterdocs-step-${role}-${counter}`;
    });
};

const uniqueStepButtonIds = (root) => {
    if (!root || typeof MutationObserver === "undefined") return null;

    renameStepButtons(root);

    const observer = new MutationObserver(() => renameStepButtons(root));
    observer.observe(root, { childList: true, subtree: true });

    return observer;
};

export default uniqueStepButtonIds;
