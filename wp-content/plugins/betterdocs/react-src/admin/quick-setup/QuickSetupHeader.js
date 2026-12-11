import React, { useState, useEffect, useCallback } from "react";
import { __ } from "@wordpress/i18n";
import { Logo, IconSun, IconMoon } from "../../icons";
import { setDarkMode as persistDarkMode, getInitialDarkMode } from "../utils/darkMode";
import { apiFetch, toastAlert } from "../utils";

/* Quick Setup top bar — same design as the dashboard betterdocs-dashboard-header-top:
   BetterDocs logo on the left, dark-mode switcher on the right.
   Uses the SAME switcher as the dashboard (utils/darkMode): the choice is stored
   in the `betterdocs_admin_dark_mode` cookie — never the database — so toggling
   here carries to every other admin screen and never creates `betterdocs_settings`
   (which would hide the Quick Setup menu).
   "Exit Setup" retires the wizard for someone who doesn't want to run it
   (they set things up on the Settings screen instead): without it the menu
   item stays and every reactivation lands on the wizard again. */

const QuickSetupHeader = () => {
    const [darkMode, setDarkMode] = useState(getInitialDarkMode);

    useEffect(() => {
        persistDarkMode(darkMode);
    }, [darkMode]);

    const handleToggle = useCallback(() => {
        setDarkMode((mode) => !mode);
    }, []);

    const [skipping, setSkipping] = useState(false);

    const handleSkip = useCallback(() => {
        // Exiting retires the wizard for good, so ask first.
        if (
            !window.confirm(
                __(
                    "Exit Quick Setup? The setup wizard will not be shown again. You can configure BetterDocs from the Settings page at any time.",
                    "betterdocs"
                )
            )
        ) {
            return;
        }
        setSkipping(true);
        apiFetch.post("quick-setup/skip").then((res) => {
            if (res === true) {
                const url = new URL(window.location.href);
                url.search = "";
                url.searchParams.set("page", "betterdocs-admin");
                window.location.replace(url.href);
                return;
            }
            toastAlert("error", __("Something went wrong.", "betterdocs"));
            setSkipping(false);
        });
    }, []);

    return (
        <div className="betterdocs-dashboard-header-top betterdocs-quick-setup-header-top">
            <div className="betterdocs-dashboard-container">
                <div className="betterdocs-row betterdocs-logo-action">
                    <div className="betterdocs-dashboard-header-left betterdocs-dashboard-header-items">
                        <div className="betterdocs-dashboard-logo">
                            <Logo />
                        </div>
                    </div>
                    <div className="betterdocs-dashboard-header-right betterdocs-dashboard-header-items">
                        <ul className="betterdocs-dashboard-header-action-list betterdocs-text-align-right">
                            <li>
                                <button
                                    type="button"
                                    onClick={handleSkip}
                                    disabled={skipping}
                                    className="betterdocs-quick-setup-skip"
                                >
                                    {__("Exit Setup", "betterdocs")}
                                </button>
                            </li>
                            <li>
                                <button
                                    type="button"
                                    onClick={handleToggle}
                                    className="betterdocs-dashboard-header-action betterdocs-dashboard-header-action-mode"
                                    aria-label={__("Toggle dark mode", "betterdocs")}
                                >
                                    {darkMode ? <IconMoon /> : <IconSun />}
                                </button>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    );
};

export default QuickSetupHeader;
