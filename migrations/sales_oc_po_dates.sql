-- ---------------------------------------------------------------------------
-- OC date and PO received date changes
--
-- The Sales Performance Dashboard dates each PO received by its order
-- confirmation (OC) date. An OC's date is the day it was created unless
-- someone sets an earlier or corrected date; each change is kept here with
-- who made it, when and why. The latest row for an OC is its OC date.
--
-- PO received dates (salescase.podate) can also be corrected on the sales
-- case page; each correction is kept in sales_po_date_changes.
--
-- Idempotent and non-destructive; safe to run more than once.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS sales_oc_date_changes (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    orderno       INT NOT NULL,
    salescaseref  VARCHAR(40) NOT NULL,
    old_date      DATE NOT NULL,
    new_date      DATE NOT NULL,
    reason        VARCHAR(500) NOT NULL,
    changed_by    VARCHAR(50) NOT NULL,
    changed_at    DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_oc_date_order (orderno, id),
    KEY idx_oc_date_case (salescaseref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS sales_po_date_changes (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    salescaseref  VARCHAR(40) NOT NULL,
    old_podate    DATETIME NULL,
    new_podate    DATETIME NOT NULL,
    reason        VARCHAR(500) NOT NULL,
    changed_by    VARCHAR(50) NOT NULL,
    changed_at    DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_po_date_case (salescaseref, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
