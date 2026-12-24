ALTER TABLE {{prefix}}hit
  ADD COLUMN finalState VARCHAR(63) /*!40100 COMMENT 'Final state for this hit (e.g. step2, completed, abandoned, error)'*/;
ALTER TABLE {{prefix}}hit
  ADD COLUMN extra VARCHAR(1023) DEFAULT NULL /*!40100 COMMENT 'Additional info, errors, JSON payload, etc.'*/;
