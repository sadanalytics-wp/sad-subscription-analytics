<?php
/**
 * Shared close glyph, used by every modal and panel close button that renders
 * the 18x18 cross. Extracted at phase-5 Task 42 from five byte-identical copies.
 *
 * ⚠ TWO DIFFERENT COUNTS DESCRIBE THIS FILE. They answer different questions
 * and both are correct:
 *   - INCLUDE SITES: how many files carry `include ... close-icon.php`. That is
 *     the number a grep returns, and it is the smaller one.
 *   - RENDERED OCCURRENCES: how many times the glyph reaches a page. Larger,
 *     because manual-modal-header.php is one include site and is itself
 *     included by each manual modal, so its single include renders once per
 *     modal.
 * The two diverged during this very task: its second half folded the manual
 * modals' whole header, close button included, into manual-modal-header.php,
 * which cut the include sites without changing the rendered occurrences.
 * tests/test-shared-view-templates.php counts INCLUDE SITES. This docblock
 * writes no count of either; state the unit if you add one, or the two read
 * as a contradiction.
 *
 * A TEMPLATE, not a helper function. A helper would have to be registered in two
 * hand-maintained lists that must stay in sync (SadAnalytics_Admin_Pages::load_component_partials()
 * and SadAnalytics_Markup_Snapshot::COMPONENT_FILES); a template needs neither, which is
 * the breakdown-pie.php precedent.
 *
 * ⚠ DELIBERATELY NOT UNDER admin/views/partials/. SadAnalytics_Partial_Scope::all_renderable()
 * discovers partials from disk so that none can escape the class facet. A template
 * placed there would be rendered into class-golden.json -- moving a golden phase 5
 * pins -- and would fail the per-partial classes non-empty assertion, because an
 * icon glyph carries no class attribute. Giving it one would change the rendered
 * markup at every rendered occurrence, which is the single thing this
 * extraction must not do. admin/views/shared/ sits outside that walk, as
 * admin/views/tabs/ does.
 *
 * ⚠ BYTE-EXACT OUTPUT IS THE CONTRACT. This file emits the glyph followed by
 * exactly one newline. Callers write four tabs, then the include, then their own
 * line break -- which PHP consumes, as it always consumes a single newline
 * directly after a closing tag. Add a blank line below, or lose the trailing one,
 * and the rendered line changes. Pinned by tests/test-shared-view-templates.php.
 *
 * ⚠ NO GOLDEN PINS THIS. Measured at the extraction: the modal occurrences of
 * the time (the manual modals plus target-modal; tab-email-digest is a tab, not
 * a modal) appeared only in class-golden.json, and the class facet cannot see
 * this glyph -- it carries no class attribute and is its button's only child.
 * The manual modals have since left the core goldens altogether (Milestone
 * 3.4b). The goldens staying identical across this extraction is therefore
 * consistent with it, not evidence for it.
 * The test above is the only thing standing between this file and a silent
 * rendered-output change.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.2.33
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M18 6L6 18M6 6l12 12"/></svg>
