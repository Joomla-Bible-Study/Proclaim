-- language had no default on six tables, so an insert that left it out failed
-- in strict SQL mode. '*' is Joomla's "all languages". Each MODIFY restates the
-- column's comment, which it would otherwise drop, and each ALTER carries one
-- clause, because Joomla's schema checker reads only the first.
ALTER TABLE `#__bsms_comments`
    MODIFY `language` CHAR(7) NOT NULL DEFAULT '*' COMMENT 'The language code for the Comments.';

ALTER TABLE `#__bsms_locations`
    MODIFY `language` CHAR(7) NOT NULL DEFAULT '*';

ALTER TABLE `#__bsms_mediafiles`
    MODIFY `language` CHAR(7) NOT NULL DEFAULT '*' COMMENT 'The language code for the MediaFile.';

ALTER TABLE `#__bsms_series`
    MODIFY `language` CHAR(7) NOT NULL DEFAULT '*' COMMENT 'The language code for the Series.';

ALTER TABLE `#__bsms_studies`
    MODIFY `language` CHAR(7) NOT NULL DEFAULT '*' COMMENT 'The language code for the Studies.';

ALTER TABLE `#__bsms_teachers`
    MODIFY `language` CHAR(7) NOT NULL DEFAULT '*' COMMENT 'The language code for the Teachers.';
