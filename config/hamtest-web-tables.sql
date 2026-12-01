-- Web-only additions to the hamtest question database (topic slugs and topic groups).
--
-- bin/sync-questions.php runs this on every fresh copy of the database it downloads from the admin
-- (api.testy.cloud), before the copy replaces filestorage/hamtest.sqlite3. The admin and the mobile apps do not
-- use these columns and tables, so they are not in the admin database.
--
-- Strings use single quotes: double quotes are identifiers in SQL, and SQLite builds may reject them as strings.

PRAGMA foreign_keys = 0;

CREATE TABLE Topic_before_web_columns AS SELECT *
                                          FROM Topic;

DROP TABLE Topic;

CREATE TABLE Topic (
    topicId       INT     PRIMARY KEY,
    shortName     TEXT    NOT NULL,
    questionCount INT     NOT NULL,
    [order]       INT,
    slug          TEXT    UNIQUE,
    topicGroupId  INTEGER
);

INSERT INTO Topic (
                      topicId,
                      shortName,
                      questionCount,
                      [order]
                  )
                  SELECT topicId,
                         shortName,
                         questionCount,
                         [order]
                    FROM Topic_before_web_columns;

DROP TABLE Topic_before_web_columns;

PRAGMA foreign_keys = 1;


UPDATE Topic SET slug = 'predpisy-itu' WHERE topicId = 1;
UPDATE Topic SET slug = 'predpisy-cept' WHERE topicId = 2;
UPDATE Topic SET slug = 'predpisy-cr' WHERE topicId = 3;
UPDATE Topic SET slug = 'kmitocty-a-druhy-provozu' WHERE topicId = 4;
UPDATE Topic SET slug = 'hlaskovaci-abeceda-ceska' WHERE topicId = 5;
UPDATE Topic SET slug = 'hlaskovaci-abeceda-mezinarodni' WHERE topicId = 6;
UPDATE Topic SET slug = 'provozni-dovednosti' WHERE topicId = 7;
UPDATE Topic SET slug = 'q-kody' WHERE topicId = 8;
UPDATE Topic SET slug = 'zkratky' WHERE topicId = 9;
UPDATE Topic SET slug = 'prefixy' WHERE topicId = 10;
UPDATE Topic SET slug = 'elektricka-a-radiova-teorie' WHERE topicId = 11;
UPDATE Topic SET slug = 'soucastky' WHERE topicId = 12;
UPDATE Topic SET slug = 'elektricke-obvody' WHERE topicId = 13;
UPDATE Topic SET slug = 'radiove-prijimace' WHERE topicId = 14;
UPDATE Topic SET slug = 'radiove-vysilace' WHERE topicId = 15;
UPDATE Topic SET slug = 'anteny-a-vedeni' WHERE topicId = 16;
UPDATE Topic SET slug = 'sireni-radiovych-vln' WHERE topicId = 17;
UPDATE Topic SET slug = 'mereni-velicin' WHERE topicId = 18;
UPDATE Topic SET slug = 'ruseni' WHERE topicId = 19;
UPDATE Topic SET slug = 'bezpecnost' WHERE topicId = 20;

UPDATE Topic SET topicGroupId = 1 WHERE topicId IN (1, 2, 3);
UPDATE Topic SET topicGroupId = 2 WHERE topicId IN (4, 5, 6, 7, 8, 9, 10);
UPDATE Topic SET topicGroupId = 3 WHERE topicId IN (11, 12, 13, 14, 15, 16, 17, 18, 19, 20);


CREATE TABLE TopicGroup (
    topicGroupId INTEGER PRIMARY KEY,
    name         TEXT    NOT NULL,
    [order]      INTEGER NOT NULL
);

INSERT INTO TopicGroup (topicGroupId, name, [order])
VALUES
    (1, 'Radiokomunikační předpisy', 1),
    (2, 'Radiokomunikační provoz', 2),
    (3, 'Elektrotechnika a radiotechnika', 3)
;
