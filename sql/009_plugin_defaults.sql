-- Keep the built-in plugins on for existing installs now that missing plugin rows mean "off".

INSERT IGNORE INTO plugins (plugin, enabled) VALUES
    ('core', 1),
    ('ssl', 1),
    ('database', 1);
