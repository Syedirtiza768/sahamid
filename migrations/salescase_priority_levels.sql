-- ---------------------------------------------------------------------------
-- Sales case priority levels: 1 = Normal, 2 = High, 3 = Very High
--
-- salescase.priority used to hold the words 'low', 'medium' (the default) and
-- 'high'. It now holds the numbers 1, 2 and 3:
--     'low', 'medium', '' and anything else  ->  1 (Normal)
--     'high'                                  ->  2 (High)
-- Very High (3) is new, so no existing case gets it.
--
-- Before converting, the old word of every case is copied into
-- salescase_priority_old (salescaseindex, old priority) so the change can be
-- looked up or undone.
--
-- Idempotent; safe to run more than once. Run it BEFORE deploying the PHP
-- changes that read priority as a number.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS salescase_priority_old (
    salescaseindex  INT NOT NULL,
    salescaseref    VARCHAR(40) NOT NULL,
    old_priority    VARCHAR(10) NOT NULL,
    copied_at       DATETIME NOT NULL,
    PRIMARY KEY (salescaseindex)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

INSERT IGNORE INTO salescase_priority_old (salescaseindex, salescaseref, old_priority, copied_at)
SELECT salescaseindex, salescaseref, priority, NOW()
FROM salescase
WHERE CAST(priority AS CHAR) NOT IN ('1', '2', '3');

UPDATE salescase
SET priority = CASE WHEN CAST(priority AS CHAR) = 'high' THEN '2' ELSE '1' END
WHERE CAST(priority AS CHAR) NOT IN ('1', '2', '3');

ALTER TABLE salescase
    MODIFY priority TINYINT UNSIGNED NOT NULL DEFAULT 1;

-- Rollback (restores the old words; Very High cases become 'high'):
--   ALTER TABLE salescase MODIFY priority VARCHAR(10) NOT NULL DEFAULT 'medium';
--   UPDATE salescase s JOIN salescase_priority_old o ON o.salescaseindex = s.salescaseindex
--      SET s.priority = o.old_priority;
--   UPDATE salescase SET priority = 'high' WHERE priority IN ('2', '3');
--   UPDATE salescase SET priority = 'medium' WHERE priority = '1';
