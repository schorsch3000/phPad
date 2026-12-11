-- Tags on pads ('tags' in the config). A pad has each tag once; deleting the pad removes its tags.
-- Tags are stored normalized (see Tags::normalize()). The second index finds the pads with a tag.
CREATE TABLE pad_tags (
    pad INTEGER NOT NULL REFERENCES pads (num) ON DELETE CASCADE,
    tag TEXT    NOT NULL,
    PRIMARY KEY (pad, tag)
) WITHOUT ROWID;
CREATE INDEX pad_tags_tag ON pad_tags (tag, pad);
