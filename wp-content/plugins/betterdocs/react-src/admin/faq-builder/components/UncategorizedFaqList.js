import { __, _n, sprintf } from "@wordpress/i18n";
import React, { useEffect, useState } from "react";
import { toast } from "react-toastify";
import Swal from "sweetalert2";
import { useQueryClient } from "@tanstack/react-query";
import UncategorizedFaq from "./UncategorizedFaq";
import { deleteFaqs, scrollExpandedIntoView } from "../utils/function";
import { useFAQ } from "../../components/FAQContext";
import { useFAQScope } from "../context/ScopeContext";

// icons
import { ReactComponent as Delete } from "./../assets/images/delete.svg";
import { ReactComponent as DownArrow } from "./../assets/images/down-arrow.svg";
import FaqLoader from "../utils/FaqLoader";

const UncategorizedFaqList = ({
    categoriesLoading,
    allFaqCategories,
    reFetchCategories,
    allUncategorizedFaq,
    setFetchUncategorizedFaq,
    categoryExpanded,
    setCategoryExpanded,
    setCreateFaqAt,
    faqExpanded,
    setFaqExpanded,
    setReFetchFaqForCategory,
    uncategorizedFaqLoading,
    uncategorizedFaqFetching,
    highlightGroupId,
}) => {
    const { bumpStats } = useFAQ();
    const { taxonomy } = useFAQScope();
    const queryClient = useQueryClient();

    // True while "Delete all" runs, so it can't be started twice.
    const [deletingAll, setDeletingAll] = useState(false);

    // Focus target after a FAQ is created without a group: open + scroll the
    // panel so the new FAQ row (which flashes itself) is visible.
    const isHighlighted = highlightGroupId === "uncategorized";
    useEffect(() => {
        if (!isHighlighted) return;
        setCategoryExpanded("uncategorized");
        setFetchUncategorizedFaq && setFetchUncategorizedFaq();
        scrollExpandedIntoView("ctg-uncategorized");
    }, [isHighlighted]);

    const handleShow = () => {
        if (categoryExpanded == "uncategorized") {
            setCategoryExpanded(undefined);
        } else {
            setCategoryExpanded("uncategorized");
            // Fetch on open (like the categorized groups) so the loader shows.
            setFetchUncategorizedFaq && setFetchUncategorizedFaq();
        }
    };

    const total = allUncategorizedFaq?.length || 0;

    // Remove deleted FAQs from the cached bucket (like the single delete does)
    // instead of refetching it, then refresh the stat cards.
    const dropFromBucket = (ids) => {
        if (!ids?.length) return;
        const gone = new Set(ids);
        queryClient.setQueryData(["uncategorizedFaq", taxonomy], (old) =>
            (old || []).filter((faq) => !gone.has(faq?.ID))
        );
        if (gone.has(faqExpanded)) {
            setFaqExpanded(undefined);
        }
        bumpStats();
    };

    // Delete every FAQ in this tab's Uncategorized bucket.
    const deleteAll = () => {
        const ids = (allUncategorizedFaq || []).map((faq) => faq?.ID);
        if (!ids.length || deletingAll) return;
        Swal.fire({
            title: sprintf(
                /* translators: %d: number of uncategorized FAQs. */
                _n(
                    "Delete %d uncategorized FAQ?",
                    "Delete all %d uncategorized FAQs?",
                    ids.length,
                    "betterdocs"
                ),
                ids.length
            ),
            text: _n(
                "This permanently deletes it and cannot be undone.",
                "This permanently deletes them and cannot be undone.",
                ids.length,
                "betterdocs"
            ),
            icon: "warning",
            showCancelButton: true,
            // A stray Enter must not delete the whole bucket.
            focusCancel: true,
            confirmButtonText: _n("Yes, delete it!", "Yes, delete them!", ids.length, "betterdocs"),
            cancelButtonText: __("Cancel", "betterdocs"),
            customClass: {
                popup: "betterdocs-bulk-action-popup",
            },
        }).then((result) => {
            if (!result.isConfirmed) return;
            setDeletingAll(true);
            const progressText = (done, all) =>
                sprintf(
                    /* translators: 1: FAQs deleted so far, 2: FAQs to delete. */
                    __("Deleting FAQs… %1$d of %2$d", "betterdocs"),
                    done,
                    all
                );
            const progressToast = toast.info(progressText(0, ids.length), {
                autoClose: false,
                closeOnClick: false,
            });
            deleteFaqs(ids, (done, all) => {
                toast.update(progressToast, { render: progressText(done, all) });
            })
                .then(({ deleted, failed }) => {
                    toast.dismiss(progressToast);
                    dropFromBucket(deleted);
                    if (deleted.length) {
                        toast.success(
                            sprintf(
                                /* translators: %d: number of FAQs deleted. */
                                _n("%d FAQ deleted.", "%d FAQs deleted.", deleted.length, "betterdocs"),
                                deleted.length
                            )
                        );
                    }
                    if (failed.length) {
                        toast.error(
                            sprintf(
                                /* translators: %d: number of FAQs that could not be deleted. */
                                _n("%d FAQ could not be deleted.", "%d FAQs could not be deleted.", failed.length, "betterdocs"),
                                failed.length
                            )
                        );
                        setFetchUncategorizedFaq && setFetchUncategorizedFaq();
                    }
                })
                .catch((err) => {
                    toast.dismiss(progressToast);
                    // Keep what the earlier batches already removed in sync.
                    dropFromBucket(err?.deleted);
                    err?.name
                        ? toast.error(`${err?.name}: ${err?.message}`)
                        : toast.error(`${err?.message}`);
                    setFetchUncategorizedFaq && setFetchUncategorizedFaq();
                })
                .finally(() => setDeletingAll(false));
        });
    };

    return (
        <div className="bd-faq-ctg" data-bd-expand-id="ctg-uncategorized">
            <div className="bd-faq-ctg-head">
                <div
                    className="bd-faq-ctg-title-wrap"
                    onClick={() => handleShow()}
                    style={{ cursor: "pointer" }}
                >
                    <h3 className="bd-faq-ctg-title">
                        {__("Uncategorized", "betterdocs")}
                    </h3>
                    {allUncategorizedFaq?.length > 0 && (
                        <span className="bd-faq-ctg-meta">
                            <span className="bd-faq-ctg-meta-count">
                                {`${allUncategorizedFaq.length} `}
                                {allUncategorizedFaq.length === 1
                                    ? __("question", "betterdocs")
                                    : __("questions", "betterdocs")}
                            </span>
                        </span>
                    )}
                </div>
                {total > 0 && (
                    <button
                        type="button"
                        className="bd-faq-button-reset bd-faq-action-button delete-icon"
                        title={__("Delete all uncategorized FAQs", "betterdocs")}
                        aria-label={__("Delete all uncategorized FAQs", "betterdocs")}
                        disabled={deletingAll}
                        onClick={() => deleteAll()}
                    >
                        <Delete />
                    </button>
                )}
                <button
                    type="button"
                    className={`bd-faq-accordion-icon ${categoryExpanded == "uncategorized" ? "active" : ""
                        }`}
                    onClick={() => handleShow()}
                >
                    <DownArrow />
                </button>
            </div>
            <div
                className={`bd-faq-category-body ${categoryExpanded == "uncategorized" ? "active" : ""
                    }`}
            >
                <div style={{ overflow: "hidden" }}>
                    <div className="bd-faq-category-body-inner">
                        {categoryExpanded == "uncategorized" &&
                            // Only show the loader on the initial load — NOT on a
                            // background refetch (isFetching). A refetch fires after
                            // editing/saving an uncategorized FAQ; swapping the whole
                            // list for the loader there collapsed the open edit form
                            // abruptly. Matching the categorized FaqList (which keys
                            // off isLoading only) keeps the accordion open and the
                            // slide-transition smooth.
                            (uncategorizedFaqLoading ? (
                                <FaqLoader />
                            ) : (
                            allUncategorizedFaq?.map((faq) => (
                                <UncategorizedFaq
                                    key={faq?.ID}
                                    data={faq}
                                    reFetchFaqList={setFetchUncategorizedFaq}
                                    categoriesLoading={categoriesLoading}
                                    allFaqCategories={allFaqCategories}
                                    reFetchCategories={reFetchCategories}
                                    setCreateFaqAt={setCreateFaqAt}
                                    faqExpanded={faqExpanded}
                                    setFaqExpanded={setFaqExpanded}
                                    setReFetchFaqForCategory={
                                        setReFetchFaqForCategory
                                    }
                                    settings={betterdocsFaq?.betterdocs_settings}
                                />
                            ))
                            ))}
                    </div>
                </div>
            </div>
        </div>
    );
};

export default UncategorizedFaqList;
