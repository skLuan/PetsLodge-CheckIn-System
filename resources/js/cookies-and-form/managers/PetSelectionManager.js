/**
 * PetSelectionManager - Which pet the step-2 form is editing (Plan 05, Bug 1)
 *
 * "Add Pet" vs "Save Pet" used to be decided by whichever `.pill.selected`
 * happened to be in the DOM. Pill selection is shared by every step, so it
 * went stale in both directions:
 *
 * - Selected by another step — "Same feeding for all" (step 3) selects every
 *   pill, and a pill clicked on step 3 stays selected. Back on step 2, the
 *   next "Add Pet" OVERWROTE that pet instead of adding a new one.
 * - Lost while editing — step 2 rebuilds the pills (without `.selected`) on
 *   every data change, e.g. a fast check-in pill or a delete. The next
 *   "Save Pet" then APPENDED a duplicate instead of updating.
 *
 * The edited pet is now explicit state: set only by clicking a pill on the
 * pet-info step, cleared on save, deselect or removal. The pills mirror it
 * (`applyToPills`), never the other way round.
 */

/** @type {number|null} */
let editingIndex = null;

class PetSelectionManager {
    /**
     * @returns {number|null} Index of the pet loaded into #petInfoForm, or null in "add" mode.
     */
    static getEditingIndex() {
        return editingIndex;
    }

    /**
     * @param {number} index - Pet index whose data was just loaded into the form.
     */
    static startEditing(index) {
        editingIndex = Number.isInteger(index) ? index : null;
    }

    static stopEditing() {
        editingIndex = null;
    }

    /**
     * Keep the edited index pointing at the same pet after a removal.
     *
     * @param {number} removedIndex
     * @returns {boolean} True when the edited pet itself was removed (the form must be cleared).
     */
    static handlePetRemoved(removedIndex) {
        if (editingIndex === null) return false;

        if (removedIndex === editingIndex) {
            editingIndex = null;
            return true;
        }

        if (removedIndex < editingIndex) {
            editingIndex -= 1;
        }

        return false;
    }

    /**
     * Make #petPillsContainer show exactly the edited pet as selected.
     * Call after the pills are rebuilt and on entering the pet-info step.
     */
    static applyToPills() {
        document.querySelectorAll("#petPillsContainer .pill").forEach((pill) => {
            const index = parseInt(pill.dataset.index, 10);
            pill.classList.toggle("selected", editingIndex !== null && index === editingIndex);
        });
    }
}

export { PetSelectionManager };
