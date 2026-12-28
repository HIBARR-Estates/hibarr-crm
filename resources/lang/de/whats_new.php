<?php

return [
    'menu' => [
        'label' => 'Neuigkeiten',
        'new_badge' => 'Neu',
        'unseen_count' => '{{count}} neu',
    ],

    'banner' => [
        'label' => 'Neu im CRM',
        'new' => 'Neu',
        'cta' => 'Neuigkeiten ansehen',
        'dismiss' => 'Schließen',
        'more' => '+{{count}} weitere neue',
    ],

    'page' => [
        'title' => 'Neuigkeiten',
        'subtitle' => 'Neue Funktionen und Verbesserungen im CRM, wie man sie nutzt, und zu jeder eine geführte Tour.',
        'new_for_you' => 'Neu für Sie',
        'new_for_you_hint' => 'Öffnen Sie eine Funktion, um zu lesen, wie sie funktioniert. Nach dem Öffnen zählt sie nicht mehr als neu.',
        'earlier' => 'Früher',
        'guided_tours' => 'Geführte Touren',
        'guided_tours_hint' => 'Alle Rundgänge im CRM. Starten Sie einen, um durch die jeweilige Seite geführt zu werden.',
        'filter_label' => 'Nach Bereich filtern',
        'all_categories' => 'Alle',
        'search_placeholder' => 'Funktionen suchen',
        'search_label' => 'Funktionen suchen',
        'empty_new' => 'Sie sind auf dem neuesten Stand. Seit Ihrem letzten Besuch gibt es nichts Neues.',
        'empty_all' => 'Es wurde noch nichts angekündigt.',
        'no_results' => 'Keine Funktion passt zu Ihrer Suche.',
        'no_tours' => 'Für Ihr Konto sind noch keine geführten Touren verfügbar.',
        'kind_new' => 'Neu',
        'kind_improved' => 'Verbessert',
        'unread' => 'Noch nicht geöffnet',
        'has_tour' => 'Geführte Tour',
        'completed' => 'Abgeschlossen',
        'start' => 'Starten',
        'replay' => 'Wiederholen',
        'start_tour' => 'Geführte Tour starten',
        'go_to_feature' => 'Zur Funktion',
        'close' => 'Schließen',
        'how_to_use' => 'So nutzen Sie es',
        'published_on' => 'Veröffentlicht am {{date}}',
        'view_details' => 'Details ansehen',
        'starting_tour' => 'Tour wird geöffnet…',
        'replay_guide' => 'Anleitung wiederholen',
        'show_more' => 'Mehr anzeigen ({{count}} weitere)',
    ],

    'categories' => [
        'general' => 'Allgemein',
        'dashboard' => 'Dashboard',
        'leads' => 'Leads',
        'deals' => 'Deals',
        'tasks' => 'Aufgaben',
        'meetings' => 'Meetings',
        'calls' => 'Anrufe',
        'properties' => 'Immobilien',
        'projects' => 'Projekte',
        'partners' => 'Partner',
        'reports' => 'Berichte',
        'settings' => 'Einstellungen',
        'agent-workspace' => 'Agenten-Arbeitsbereich',
    ],

    'errors' => [
        'not_found' => 'Diese Funktion ist für Sie nicht verfügbar.',
        'no_tour_target' => 'Für diese Tour gibt es noch keinen Datensatz. Öffnen Sie zuerst einen Datensatz dieses Typs.',
        'tour_failed' => 'Die Tour konnte nicht geöffnet werden. Bitte versuchen Sie es erneut.',
    ],

    'tour' => [
        'next' => 'Weiter',
        'back' => 'Zurück',
        'done' => 'Fertig',
        'skip' => 'Überspringen',
        'steps' => [
            'header' => [
                'title' => 'Alles Neue an einem Ort',
                'body' => 'Jedes Mal, wenn wir im CRM etwas hinzufügen oder verbessern, wird es hier mit einer kurzen Anleitung angekündigt.',
            ],
            'filters' => [
                'title' => 'Eine Funktion finden',
                'body' => 'Filtern Sie nach Bereich des CRM oder suchen Sie nach Namen.',
            ],
            'new_for_you' => [
                'title' => 'Was Sie noch nicht gesehen haben',
                'body' => 'Kürzlich veröffentlichte Funktionen, die Sie noch nicht geöffnet haben. Öffnen Sie eine, um zu lesen, wie sie funktioniert, und ihre Tour zu starten. Die Zahl in der Seitenleiste zählt diese.',
            ],
            'earlier' => [
                'title' => 'Alles, was vorher veröffentlicht wurde',
                'body' => 'Ältere Funktionen, nach Monat gruppiert. Öffnen Sie sie jederzeit wieder, wenn Sie die Anleitung brauchen.',
            ],
            'guided_tours' => [
                'title' => 'Alle geführten Touren',
                'body' => 'Alle Rundgänge im CRM. Starten Sie einen, und Sie werden mit laufender Tour auf die Seite gebracht.',
            ],
            'closing' => [
                'title' => 'Sie sind bereit',
                'body' => 'Kommen Sie über „Neuigkeiten“ unten in der Seitenleiste zurück. Diese Anleitung können Sie jederzeit über „Anleitung wiederholen“ oben wiederholen.',
            ],
        ],
    ],

    'tours' => [
        'whats-new-v1' => [
            'title' => 'Neuigkeiten',
            'description' => 'So funktioniert diese Seite: neue Funktionen, ältere und die Touren.',
        ],
        'personal-dashboard-v1' => [
            'title' => 'Ihr Dashboard',
            'description' => 'Ihr Tag auf einen Blick: die Kennzahlen, Ihre Aufgaben, Pipelines und Termine.',
        ],
        'team-dashboard-v1' => [
            'title' => 'Team-Dashboard',
            'description' => 'Netzwerksummen, die Netzwerkkarte, Provisionsverlauf und aktuelle Provisionen.',
        ],
        'leads-list-v1' => [
            'title' => 'Lead-Liste',
            'description' => 'Zahlen, Schnellfilter, Suche, Import und Sammelaktionen in der Lead-Liste.',
        ],
        'lead-redesign-v1' => [
            'title' => 'Lead-Seite',
            'description' => 'Status, nächster Schritt, KI-Zusammenfassung, Tabs und Schnellaktionen eines Leads. Öffnet Ihren zuletzt bearbeiteten Lead.',
        ],
        'deals-list-v1' => [
            'title' => 'Deal-Liste',
            'description' => 'Tabellen- und Board-Ansicht, Pipelines, Filter und Sammelaktionen in der Deal-Liste.',
        ],
        'deal-redesign-v1' => [
            'title' => 'Deal-Seite',
            'description' => 'Wert, Pipeline-Phasen und ihre Anforderungen, KI-Zusammenfassung und Tabs eines Deals. Öffnet Ihren zuletzt bearbeiteten Deal.',
        ],
        'tasks-list-v1' => [
            'title' => 'Aufgaben',
            'description' => 'Listen- und Board-Ansicht, Schnellfilter, Gruppierung und Sammelaktionen für Aufgaben.',
        ],
        'preferences-v1' => [
            'title' => 'Präferenzen',
            'description' => 'Ihre Zeitzone, In-App-Hinweise und welche Benachrichtigungen Sie erhalten.',
        ],
        'reminder-preferences-v1' => [
            'title' => 'Erinnerungseinstellungen',
            'description' => 'Wann Sie vor Meetings erinnert werden und wie Sie zu den Standardwerten zurückkehren.',
        ],
    ],

    'entries' => [
        'whats-new-banner' => [
            'title' => 'Ein Hinweis auf neue Funktionen',
            'summary' => 'Neue Funktionen erscheinen jetzt in einer Leiste oben auf der Seite, damit Sie nicht danach suchen müssen.',
            'body' => 'Wenn etwas Neues veröffentlicht wird, weist Sie eine Leiste oben auf der Seite darauf hin. Wählen Sie Neuigkeiten ansehen, um zu lesen, wie es funktioniert, oder schließen Sie die Leiste, um sie auszublenden. Durch das Schließen gilt die Funktion nicht als gelesen; sie bleibt unter Neuigkeiten, bis Sie sie öffnen.',
            'guide' => [
                '1' => 'Wenn eine Funktion veröffentlicht wird, erscheint oben auf der Seite eine Leiste.',
                '2' => 'Wählen Sie Neuigkeiten ansehen, um die Details unter Neuigkeiten zu öffnen.',
                '3' => 'Wählen Sie die Schaltfläche zum Schließen, um die Leiste auszublenden. Die Funktion bleibt unter Neuigkeiten.',
            ],
        ],
        'lead-last-contacted' => [
            'title' => 'Sehen Sie, wann ein Lead zuletzt kontaktiert wurde',
            'summary' => 'Eine neue Karte auf der Lead-Seite zeigt die letzten 30 Tage mit Anrufen, WhatsApp-Nachrichten, E-Mails und Meetings.',
            'body' => 'Die Karte zeigt, wie lange Ihr letzter Kontakt her ist, und einen Block für jeden der letzten 30 Tage: dunkel, wenn Sie sich gemeldet haben, blau, wenn der Lead geantwortet hat. Ein Meeting zählt, sobald als Ergebnis teilgenommen, teilweise teilgenommen oder verschoben erfasst ist. Notizen, Aufgaben und Statusänderungen zählen nicht. Jeder, der den Lead öffnen darf, sieht diese Zeiten, auch für Anrufe und E-Mails zu seinen Deals, aber nur Zeitpunkt und Kanal, nie den Inhalt. Fahren Sie über einen Tag, um zu sehen, was passiert ist: jeden Anruf, jede E-Mail, WhatsApp-Nachricht oder jedes Meeting mit Uhrzeit. Lücken sieht man auf einen Blick.',
            'guide' => [
                '1' => 'Öffnen Sie einen Lead.',
                '2' => 'Suchen Sie die Karte Kontaktrhythmus oben in der rechten Seitenleiste, unter den Schnellaktionen.',
                '3' => 'Sehen Sie sich das Alter und die Blöcke an, um zu entscheiden, ob Sie sich heute melden sollten.',
            ],
        ],
        'lead-status-strip' => [
            'title' => 'Klarerer Status auf der Lead-Seite',
            'summary' => 'Der Status des Leads ist jetzt eine Leiste mit Schritten, darunter steht der nächste beste Schritt.',
            'body' => 'Der Status ist aus dem Titel in eine Leiste gewandert: Neu, Kontaktiert, In Qualifizierung, Qualifiziert und Konvertiert, die übrigen Status finden Sie unter Weitere. Der aktuelle Schritt ist in seiner Farbe gefüllt, abgeschlossene Schritte sind blass. Darunter zeigt ein Balken, was als Nächstes zu tun ist, etwa Qualifizierung starten oder Deal erstellen.',
            'guide' => [
                '1' => 'Öffnen Sie einen Lead.',
                '2' => 'Klicken Sie in der Statusleiste auf einen Schritt, um den Status zu ändern, oder öffnen Sie Weitere für Status wie Rückruf oder Verloren.',
                '3' => 'Nutzen Sie den Button im Balken unter der Leiste für den nächsten Schritt.',
            ],
        ],
        'lead-rm-scope-pill' => [
            'title' => 'Leads, die Sie als Beziehungsmanager betreuen',
            'summary' => 'Ein neuer Filter über der Lead-Liste zeigt nur die Leads, die Sie als Beziehungsmanager betreuen.',
            'body' => 'Wenn Sie Beziehungsmanager für Leads sind, die jemand anderem gehören, wählen Sie über der Lead-Liste Von mir betreut, um nur diese Leads zu sehen. Der Filter erscheint, sobald Sie für mindestens einen Lead Beziehungsmanager sind und Ihre Rolle mehr als die von Ihnen angelegten Leads zeigt. Sehen Sie über Ihrer Liste keine Filter, sind sie für Ihr Konto noch nicht eingeschaltet.',
            'guide' => [
                '1' => 'Öffnen Sie Leads.',
                '2' => 'Wählen Sie über der Liste Von mir betreut.',
                '3' => 'Öffnen Sie einen Lead, um den Stand zu sehen.',
            ],
        ],
        'lead-referrer-access' => [
            'title' => 'Von Ihnen empfohlene Leads in Ihrer Lead-Liste',
            'summary' => 'Von Ihnen empfohlene Leads erscheinen jetzt in Ihrer Lead-Liste, auch wenn sie jemand anderem gehören.',
            'body' => 'Wenn ein Lead von Ihnen empfohlen wurde, erscheint er jetzt in Ihrer Lead-Liste unter Von mir empfohlen und ist dort entsprechend markiert. Sie können ihn öffnen und seinen Fortschritt verfolgen. Bearbeiten kann ihn weiterhin der Besitzer.',
            'guide' => [
                '1' => 'Öffnen Sie Leads.',
                '2' => 'Wählen Sie über der Liste Von mir empfohlen, um nur die von Ihnen empfohlenen Leads zu sehen. Gibt es über der Liste keine Filter, stehen Ihre empfohlenen Leads mit den übrigen in der Liste.',
                '3' => 'Öffnen Sie einen Lead, der mit Von mir empfohlen markiert ist.',
            ],
        ],
        'whats-new' => [
            'title' => 'Neu: die Seite „Neuigkeiten“',
            'summary' => 'Ein Ort, an dem Sie sehen, was im CRM neu ist, wie man es nutzt, und zu jeder Funktion eine geführte Tour.',
            'body' => 'Wird eine Funktion hinzugefügt oder verbessert, erscheint sie hier mit einer kurzen Erklärung und den Schritten zur Nutzung. Funktionen, die Sie noch nicht geöffnet haben, werden in der Seitenleiste gezählt, und neue Menüpunkte tragen eine Zeit lang ein „Neu“-Abzeichen.',
            'guide' => [
                '1' => 'Klicken Sie unten in der Seitenleiste auf „Neuigkeiten“. Die Zahl zeigt, wie viele Funktionen Sie noch nicht geöffnet haben.',
                '2' => 'Öffnen Sie eine Funktion, um zu lesen, was sie tut und wie man sie nutzt.',
                '3' => 'Klicken Sie auf „Geführte Tour starten“, um mit einem Rundgang zur Funktion gebracht zu werden.',
                '4' => 'Im Bereich „Geführte Touren“ können Sie jeden Rundgang im CRM wiederholen.',
            ],
        ],
        'personal-dashboard' => [
            'title' => 'Ihr persönliches Dashboard',
            'summary' => 'Eine Startseite rund um Ihren Tag: was Sie braucht, Ihre Deals, Meetings und Provision.',
            'body' => 'Das Dashboard zeigt, was heute ansteht, Ihre Leads, Deals, Meetings und Provision als vier Kennzahlen, Ihre offenen Aufgaben nach Fälligkeit, Ihre offenen Deals nach Pipeline und Ihre Termine.',
            'guide' => [
                '1' => 'Öffnen Sie „Dashboard“ in der Seitenleiste.',
                '2' => 'Ein roter Chip an einer Kennzahl bedeutet, dass etwas Aufmerksamkeit braucht. Klicken Sie darauf, um direkt dorthin zu springen.',
                '3' => 'Erledigen oder verschieben Sie eine Aufgabe direkt in ihrer Zeile unter „Braucht Ihre Aufmerksamkeit“.',
            ],
        ],
        'team-dashboard' => [
            'title' => 'Team-Dashboard',
            'summary' => 'Sehen Sie, wie es Ihrem Netzwerk geht: Summen, eine Karte aller Personen unter Ihnen und Provisionsverläufe.',
            'body' => 'Die Team-Ansicht des Dashboards zeigt Kennzahlen für Ihr gesamtes Netzwerk, eine Karte zum Verschieben und Zoomen, um Personen zu vergleichen, die monatlich ausgezahlte Provision und die letzten Provisionsanteile.',
            'guide' => [
                '1' => 'Öffnen Sie „Dashboard“ und wechseln Sie zur Team-Ansicht.',
                '2' => 'Klicken Sie auf der Netzwerkkarte auf eine Person, um ihre eigenen Zahlen mit ihrem Netzwerk zu vergleichen.',
                '3' => 'Fahren Sie über das (i) einer Karte, um zu sehen, wie jede Zahl berechnet wird.',
            ],
        ],
        'lead-page-redesign' => [
            'title' => 'Die neue Lead-Seite',
            'summary' => 'Status, nächster Schritt, KI-Zusammenfassung und alle Teile des Leads auf einer Seite.',
            'body' => 'Die Lead-Seite hält Status und Verantwortlichen oben fest, schlägt passend zum Status den nächsten Schritt vor, fasst den Lead per KI zusammen und bringt Notizen, Aufgaben, Meetings, Dateien und Deals einen Tab entfernt.',
            'guide' => [
                '1' => 'Öffnen Sie einen beliebigen Lead aus der Lead-Liste.',
                '2' => 'Ändern Sie den Status über das Auswahlmenü neben dem Namen und folgen Sie dem Banner für den nächsten Schritt.',
                '3' => 'Nutzen Sie die Tabs für Notizen, Aufgaben, Meetings und Dateien und das ⋮-Menü für weitere Aktionen.',
            ],
        ],
        'leads-list-guide' => [
            'title' => 'Anleitung zur Lead-Liste',
            'summary' => 'Ein Rundgang durch die Lead-Liste: Zahlen, Schnellfilter, Suche, Import und Sammelaktionen.',
            'body' => 'Die Lead-Liste zeigt Summen und überfällige nächste Schritte unter dem Titel, einen Schnellfilter für diese Woche Fälliges, eine Zeile mit den aktiven Filtern in Klartext und Sammelaktualisierungen, sobald Sie Zeilen auswählen.',
            'guide' => [
                '1' => 'Öffnen Sie „Leads“ in der Seitenleiste.',
                '2' => 'Grenzen Sie die Liste mit den Chips und Filtern ein; die Zeile unter den Filtern sagt, was Sie gerade sehen.',
                '3' => 'Wählen Sie Zeilen mit den Kontrollkästchen aus, um mehrere Leads gleichzeitig zu aktualisieren.',
            ],
        ],
        'deal-page-redesign' => [
            'title' => 'Die neue Deal-Seite',
            'summary' => 'Deal-Wert, Pipeline-Phasen und ihre Anforderungen, KI-Zusammenfassung und Tabs auf einer Seite.',
            'body' => 'Die Deal-Seite hält Name, Wert und Phase oben fest, lässt Sie den Deal per Klick auf eine Phase verschieben, zeigt, was jede Phase verlangt, und bringt den ganzen Deal einen Tab entfernt.',
            'guide' => [
                '1' => 'Öffnen Sie einen beliebigen Deal aus der Deal-Liste.',
                '2' => 'Klicken Sie auf eine Phase in der Pipeline, um den Deal zu verschieben. Phasen mit Info-Symbol zeigen ihre Anforderungen.',
                '3' => 'Klicken Sie auf den Wert, um die Aufschlüsselung zu sehen, und nutzen Sie das ⋮-Menü für Notiz, Aufgabe oder Meeting.',
            ],
        ],
        'deals-list-guide' => [
            'title' => 'Anleitung zur Deal-Liste',
            'summary' => 'Ein Rundgang durch die Deal-Liste: Tabelle und Board, Pipelines, Filter und Sammelaktionen.',
            'body' => 'Wechseln Sie zwischen einer Tabelle zum Überblicken und für Sammelaktionen und einem Board, auf dem Sie Deals zwischen Phasen ziehen. Fixieren Sie eine Pipeline, setzen Sie Filter und lesen Sie die aktiven Filter in Klartext.',
            'guide' => [
                '1' => 'Öffnen Sie „Deals“ in der Seitenleiste und wählen Sie eine Pipeline.',
                '2' => 'Wechseln Sie mit dem Umschalter zwischen Tabelle und Board; ziehen Sie eine Karte, um den Deal zu verschieben.',
                '3' => 'Wählen Sie Zeilen in der Tabelle aus, um mehrere Deals gleichzeitig zu aktualisieren.',
            ],
        ],
        'tasks-workspace' => [
            'title' => 'Der Aufgaben-Arbeitsbereich',
            'summary' => 'Listen- und Board-Ansicht, Schnellfilter mit Live-Zahlen, Gruppierung und Sammelaktionen für Ihre Aufgaben.',
            'body' => 'Aufgaben zeigt offene, überfällige und heute fällige Zahlen, Schnellfilter mit Live-Zahlen, Gruppierung nach Fälligkeit oder Kategorie und ein Board, auf dem Sie Aufgaben zwischen Status ziehen.',
            'guide' => [
                '1' => 'Öffnen Sie „Aufgaben“ in der Seitenleiste.',
                '2' => 'Nutzen Sie die Schnellfilter (Mir zugewiesen, Heute fällig, Überfällig …) und „Gruppieren nach“, um die Liste zu ordnen.',
                '3' => 'Wechseln Sie zum Board, um Aufgaben zwischen Status zu ziehen, oder wählen Sie Zeilen in der Liste für Sammelaktualisierungen.',
            ],
        ],
        'preferences-guide' => [
            'title' => 'Anleitung zu den Präferenzen',
            'summary' => 'Legen Sie Ihre Zeitzone, Ihre In-App-Hinweise und die Benachrichtigungen fest, die Sie erhalten.',
            'body' => 'In den Präferenzen stellen Sie Ihre Zeitzone ein (alle Zeiten im CRM richten sich danach), wie In-App-Hinweise erscheinen und welche Benachrichtigungen Sie per E-Mail, in der App und per Push erhalten.',
            'guide' => [
                '1' => 'Öffnen Sie Ihr Kontomenü unten in der Seitenleiste und wählen Sie „Präferenzen“.',
                '2' => 'Wählen Sie Ihre Zeitzone oder lassen Sie sie mit Ihrem Browser abgleichen.',
                '3' => 'Schalten Sie jeden Benachrichtigungstyp aus, den Sie nicht möchten.',
            ],
        ],
        'reminder-preferences-guide' => [
            'title' => 'Anleitung zu den Erinnerungseinstellungen',
            'summary' => 'Legen Sie fest, wie lange vor einem Meeting Sie erinnert werden.',
            'body' => 'Legen Sie eine oder mehrere Erinnerungszeiten vor Ihren Meetings fest, schalten Sie Erinnerungen aus oder kehren Sie zu den Standardwerten 1 Stunde, 30, 15 und 5 Minuten zurück.',
            'guide' => [
                '1' => 'Öffnen Sie Ihr Kontomenü und wählen Sie „Erinnerungseinstellungen“.',
                '2' => 'Fügen Sie Erinnerungszeiten hinzu, ändern oder entfernen Sie sie und klicken Sie auf „Speichern“.',
                '3' => 'Mit „Auf Standard zurücksetzen“ kehren Sie zu den Standardzeiten zurück.',
            ],
        ],
        'agent-teams' => [
            'title' => 'Agententeams',
            'summary' => 'Fassen Sie Agenten zu Teams zusammen und legen Sie fest, was Teamkollegen von der Arbeit der anderen sehen.',
            'body' => 'Erstellen Sie Teams mit Teamleiter und Mitgliedern und legen Sie fest, ob Teamkollegen die Leads, Deals, Aufgaben, Anrufe und Meetings der anderen ansehen oder verwalten können. Ein Teamleiter sieht und bearbeitet die Datensätze seiner Mitglieder immer; niemand erhält mehr, als die eigene Rolle erlaubt.',
            'guide' => [
                '1' => 'Öffnen Sie die Einstellungen und wählen Sie Agententeams.',
                '2' => 'Klicken Sie auf Team hinzufügen, geben Sie einen Namen ein und wählen Sie bei Bedarf einen Teamleiter.',
                '3' => 'Legen Sie für Leads, Deals, Aufgaben, Anrufe und Meetings fest, was Mitglieder voneinander sehen: Verborgen, Ansehen oder Verwalten.',
                '4' => 'Fügen Sie die Personen des Teams mit Personen hinzufügen hinzu und klicken Sie dann auf Team erstellen. Jede Person kann nur in einem Team sein.',
                '5' => 'Um ein Team später zu ändern, klicken Sie in seiner Zeile auf Verwalten. Mit Eigener Zugriff geben Sie einer Person abweichenden Zugriff.',
            ],
        ],
        'lead-relationship-managers' => [
            'title' => 'Beziehungsmanager bei Leads',
            'summary' => 'Fügen Sie einem Lead einen Beziehungsmanager hinzu, damit ein zweiter Agent ihn gemeinsam mit dem Inhaber betreut.',
            'body' => 'Ein Beziehungsmanager betreut einen Lead gemeinsam mit dem Inhaber und kann ihn wie dieser sehen und bearbeiten. Sie fügen ihn auf der Lead-Seite hinzu oder entfernen ihn dort.',
            'guide' => [
                '1' => 'Öffnen Sie einen Lead.',
                '2' => 'Klicken Sie in der Kopfzeile neben Beziehungsmanager auf Beziehungsmanager hinzufügen.',
                '3' => 'Suchen Sie einen Agenten und wählen Sie ihn aus. Er erscheint sofort in der Liste.',
                '4' => 'Zum Entfernen klicken Sie auf den Avatar oder öffnen den Dialog erneut und klicken neben dem Namen auf Entfernen.',
            ],
        ],
        'lead-financial-assessments' => [
            'title' => 'Finanzbewertungen',
            'summary' => 'Erfassen Sie die Finanzen eines Leads, halten Sie sie aktuell und filtern Sie Ihre Leads danach.',
            'body' => 'Der neue Reiter Finanzen bei einem Lead enthält datierte Momentaufnahmen von Einkommen, Ersparnissen und Verpflichtungen. Jede Aktualisierung wird als neue Momentaufnahme gespeichert, sodass Sie immer sehen, was sich geändert hat, und in der Lead-Liste finden Sie Leads danach, was sie sich leisten können.',
            'guide' => [
                '1' => 'Öffnen Sie einen Lead und wählen Sie den Reiter Finanzen.',
                '2' => 'Klicken Sie auf Bewertung starten (oder Bewertung aktualisieren, sobald es eine gibt) und fügen Sie Einkommen, Ersparnisse, Finanzierungsquellen oder Verpflichtungen mit Position hinzufügen hinzu.',
                '3' => 'Legen Sie bei jeder Position Betrag, Währung und Sicherheit fest (Bestätigt, Wahrscheinlich oder Unsicher). Alles wird laufend gespeichert; mit Speichern und schließen machen Sie später weiter.',
                '4' => 'Klicken Sie auf Prüfen und abschließen, um die Summen zu kontrollieren und die Zahlen festzuhalten. Ein Entwurf zählt erst, wenn Sie das getan haben.',
                '5' => 'Um festzuhalten, dass Sie den Nachweis geprüft haben, klicken Sie bei der aktuellen Bewertung auf Als geprüft markieren.',
                '6' => 'Mit Bewertungen vergleichen sehen Sie, was sich zwischen zwei Momentaufnahmen geändert hat. In der Lead-Liste öffnen Sie Filter und wählen Finanzen, um Leads danach zu finden, was sie sich leisten können.',
            ],
        ],
        'automation-categories-pages-errors' => [
            'title' => 'Automatisierungs-Kategorien, Seiten und klarere Speicherfehler',
            'summary' => 'Gruppieren Sie Automatisierungen nach Kategorie, blättern Sie durch die Liste und sehen Sie genau, warum das Speichern abgelehnt wurde.',
            'body' => 'Jeder Bereich der Automatisierungen hat jetzt eine eigene Seite, die Liste lässt sich seitenweise durchblättern, und neben Aktiv und Pausiert gibt es Kategoriefilter. Lässt sich eine Automatisierung nicht speichern, nennt die Meldung jetzt den Schritt und was zu korrigieren ist. Bei Leads kann der Schritt „Feldwert setzen“ deutlich mehr Felder ändern – die Werte wählen Sie per Dropdown nach Namen aus.',
            'guide' => [
                '1' => 'Öffnen Sie Einstellungen, dann Automatisierung, dann Automatisierungen. Mit den Kategorie-Schaltflächen unter Aktiv und Pausiert filtern Sie die Liste, mit den Seitenschaltflächen unten blättern Sie.',
                '2' => 'Öffnen Sie eine Automatisierung und geben Sie neben Priorität eine Kategorie ein (oder wählen Sie eine bereits verwendete). Speichern Sie dann.',
                '3' => 'Fügen Sie bei einer Lead-Automatisierung einen Schritt „Feldwert setzen“ hinzu. Wählen Sie das Feld, z. B. Lead-Status, Lead-Eigentümer oder Lead-Kategorie, und dann den Wert aus dem Dropdown.',
            ],
        ],
        'automation-nova-message' => [
            'title' => 'Nova-Nachrichten aus Automatisierungen senden',
            'summary' => 'Deal- und Lead-Automatisierungen können Ihr Team jetzt über Nova in Zoho Cliq benachrichtigen.',
            'body' => 'Fügen Sie einer Deal- oder Lead-Automatisierung einen Schritt „Nova-Nachricht senden“ hinzu, um Kollegen in Zoho Cliq zu benachrichtigen, wenn sie ausgeführt wird. Schreiben Sie die Nachricht mit Platzhaltern, prüfen Sie sie in der Vorschau und wählen Sie die Empfänger: Deal-Inhaber, Lead-Inhaber, Teammitglieder oder bestimmte @hibarr.de-Adressen. In den Ausführungsdetails sehen Sie, wer die Nachricht erhalten hat und wer übersprungen wurde.',
            'guide' => [
                '1' => 'Öffnen Sie Einstellungen, dann Automatisierung, dann Automatisierungen, und öffnen oder erstellen Sie eine Deal- oder Lead-Automatisierung.',
                '2' => 'Fügen Sie einen Schritt hinzu und wählen Sie „Nova-Nachricht senden“.',
                '3' => 'Schreiben Sie die Nachricht. Fügen Sie über die Tag-Auswahl Platzhalter wie den Kundennamen ein.',
                '4' => 'Fügen Sie bei Bedarf einen Kartentitel hinzu.',
                '5' => 'Wählen Sie unter „Senden an“ die Empfänger aus oder wählen Sie bestimmte Benutzer bzw. geben Sie @hibarr.de-Adressen ein und speichern Sie.',
            ],
        ],
        'lead-dossier-engagement' => [
            'title' => 'Übersichtlicheres Marketing-Engagement bei Leads',
            'summary' => 'Sehen Sie auf einen Blick, welche Marketing-Schritte ein Lead gemacht hat.',
            'body' => 'Im Dossier eines Leads zeigt „Marketing-Engagement“ jetzt oben den Kontakt-Score und darunter eine Checkliste: ein grüner Haken für jeden Schritt, den der Lead gemacht hat, und ein leerer Kreis für die übrigen. „Übersicht“ und „Marketing-Engagement“ öffnen sich jetzt nacheinander, und beim Öffnen des Leads ist „Übersicht“ aufgeklappt.',
            'guide' => [
                '1' => 'Öffnen Sie einen Lead und suchen Sie rechts das Dossier.',
                '2' => 'Klicken Sie auf „Marketing-Engagement“, um den Kontakt-Score und die Checkliste zu sehen. Mit „Übersicht“ kehren Sie zurück.',
            ],
        ],
        'automation-manual-run' => [
            'title' => 'Automatisierung selbst ausführen',
            'summary' => 'Führen Sie jede Automatisierung für einen Lead oder Deal Ihrer Wahl aus, wann immer Sie möchten.',
            'body' => 'Öffnen Sie eine Automatisierung und klicken Sie auf „Jetzt ausführen“, um sie einmal für einen Lead oder Deal auszuführen, ohne auf den Auslöser zu warten. Bedingungen, Wartezeit und Schritte gelten weiterhin, und der Lauf erscheint im Verlauf. Für Automatisierungen, die nur auf Abruf laufen sollen, wählen Sie den neuen Auslöser „Manuell“. Die Liste der Automatisierungen ist jetzt immer gleich sortiert (höchste Priorität zuerst, dann Name), und die Spalte „Läufe“ zählt Läufe statt einzelner Schritte.',
            'guide' => [
                '1' => 'Öffnen Sie Einstellungen, dann Automatisierung, dann Automatisierungen.',
                '2' => 'Öffnen Sie das ⋮-Menü einer Automatisierung und wählen Sie „Jetzt ausführen“, oder öffnen Sie die Automatisierung und klicken Sie auf „Jetzt ausführen“.',
                '3' => 'Suchen Sie den Lead oder Deal und wählen Sie ihn aus.',
                '4' => 'Klicken Sie auf „Automatisierung ausführen“. Das Ergebnis steht im Verlauf.',
            ],
        ],
        'call-audio-settings' => [
            'title' => 'Audioeinstellungen für Anrufe',
            'summary' => 'Legen Sie an einer Stelle fest, wie jeder Anruf klingt, statt dass jeder Agent selbst einstellt.',
            'body' => 'Anrufmanager legen jetzt unter Einstellungen, Call Bridge, Audio die Mikrofonverarbeitung, die Verstärkung und die Codec-Reihenfolge für alle Leitungen oder eine einzelne Leitung fest. Das gilt für jeden Anruf, und Agenten können es im Telefon-Dock nicht mehr ändern. Die angezeigten Werte lassen sich vor dem Speichern testen.',
            'guide' => [
                '1' => 'Öffnen Sie Einstellungen, dann Call Bridge und den Tab Audio.',
                '2' => 'Wählen Sie unter Alle Leitungen ein Profil, stellen Sie Verstärkung und Schalter ein und klicken Sie auf Speichern. Für eine abweichende Leitung klicken Sie auf Leitung überschreiben und ändern nur, was abweichen soll.',
                '3' => 'Wählen Sie unter Testaufnahme Alle Leitungen oder eine Leitung, klicken Sie auf 10 s aufnehmen und sprechen Sie. Mit Bearbeitet abspielen und Unbearbeitetes Mikrofon abspielen vergleichen Sie. Die Aufnahme bleibt in Ihrem Browser.',
            ],
        ],
        'lead-contact-timer-hold-after-hours' => [
            'title' => 'Kontakt-Timer anhalten und Reaktionszeiten außerhalb der Arbeitszeiten',
            'summary' => 'Halten Sie den Kontakt-Timer eines Leads an, wenn Sie auf den Kunden warten, und sehen Sie, wann er bei Leads außerhalb der Arbeitszeiten startet.',
            'body' => 'Leads, die außerhalb der Arbeitszeiten eines Kanals eingehen, können jetzt eine eigene Startzeit und Reaktionszeit haben. Der Timer startet dann zu einer festen Uhrzeit am nächsten Arbeitstag und zählt nicht ab dem Eingang. Mit der nötigen Berechtigung können Sie einen laufenden Timer außerdem anhalten, optional mit Grund, und später fortsetzen. Ein angehaltener Timer behält seine Restzeit und gilt nicht als verspätet.',
            'guide' => [
                '1' => 'Öffnen Sie einen Lead mit laufendem Kontakt-Timer. Wenn Sie berechtigt sind, klicken Sie auf Timer anhalten, geben Sie optional einen Grund an und klicken Sie auf Anhalten.',
                '2' => 'Solange der Timer angehalten ist, zeigt das Banner, wer ihn angehalten hat und warum. Klicken Sie auf Timer fortsetzen, dann läuft die Restzeit weiter.',
                '3' => 'Bei einem Lead, der außerhalb der Arbeitszeiten eingegangen ist, zeigt das Banner, wann der Timer startet. Vorher läuft nichts ab.',
            ],
        ],
        'leads-table-v2' => [
            'title' => 'Leads-Liste ohne seitliches Scrollen',
            'summary' => 'Die Leads-Liste passt jetzt auf Ihren Bildschirm, mit den wichtigsten Angaben gebündelt in jeder Zeile.',
            'body' => 'Die Leads-Liste hat sechs statt elf Spalten, sodass Sie nicht mehr seitlich scrollen müssen. Name, Temperatur, E-Mail und Telefon stehen zusammen, der nächste Schritt zeigt die Zeit bis zum Kontakt, und Kategorie und Quelle teilen sich eine Spalte. Hat ein Lead mehrere Kategorien, sehen Sie die erste und eine +N-Schaltfläche.',
            'guide' => [
                '1' => 'Öffnen Sie Leads. Jede Zeile zeigt den Lead mit Temperatur, E-Mail und Telefon, dann den nächsten Schritt und, falls vorhanden, die Zeit bis zum Kontakt mit der Schaltfläche Anrufen.',
                '2' => 'Klicken Sie in der Spalte Kategorie und Quelle auf +N, um alle Kategorien eines Leads zu sehen.',
                '3' => 'Um nach dem Hinzufügedatum zu sortieren, nutzen Sie die Sortierpfeile neben Hinzugefügt in der Spalte Lead. Das Datum erscheint auch, wenn Sie mit der Maus über einen Lead fahren.',
            ],
        ],
        'deals-table-v2' => [
            'title' => 'Deals-Liste ohne seitliches Scrollen',
            'summary' => 'Die Deals-Liste passt jetzt auf Ihren Bildschirm, und Sie können den Berater eines Deals direkt in der Zeile ändern.',
            'body' => 'Die Deals-Liste hat fünf Spalten plus Menü statt acht, sodass Sie nicht mehr seitlich scrollen müssen. Deal, Kontakt und Telefon stehen zusammen, Phase und Quelle teilen sich eine Spalte, ebenso Aktualisiert und Erstellt. Der Berater erscheint als Text mit einem kleinen Stift: Klicken Sie darauf, um einen anderen Berater zu wählen, die Zeile aktualisiert sich sofort.',
            'guide' => [
                '1' => 'Öffnen Sie Deals. Jede Zeile zeigt den Deal mit Kontakt und Telefon, dann die Phase mit der Quelle, den Wert, den Berater mit den Beobachtern und wann der Deal zuletzt aktualisiert wurde.',
                '2' => 'Um den Berater zu ändern, fahren Sie mit der Maus über die Zeile und klicken Sie auf den kleinen Stift neben dem Berater. Suchen Sie, wählen Sie einen Berater oder Nicht zugewiesen, die Änderung wird sofort gespeichert. Klicken Sie in der Meldung auf Rückgängig, falls es ein Versehen war.',
                '3' => 'Der Stift erscheint nur für Personen, die den Deal neu zuweisen dürfen, und nicht bei gesperrten Deals.',
            ],
        ],
        'tasks-table-v2' => [
            'title' => 'Aufgabenliste ohne seitliches Scrollen',
            'summary' => 'Die Aufgabenliste passt jetzt auf Ihren Bildschirm, und Sie ändern Status und Zuständige direkt in der Zeile.',
            'body' => 'Die Aufgabenliste hat vier Spalten plus Menü statt sieben, sodass Sie nicht mehr seitlich scrollen müssen. Der zugehörige Lead oder Deal bleibt unter dem Titel, das Erstellungsdatum steht unter dem Fälligkeitsdatum und die zuweisende Person unter den Zuständigen. Der Status ist ein Dropdown in der Zeile, und mit dem kleinen Stift neben den Zuständigen wählen Sie mehrere Personen auf einmal.',
            'guide' => [
                '1' => 'Öffnen Sie Aufgaben in der Listenansicht. Jede Zeile zeigt die Aufgabe mit Lead oder Deal, den Status, das Fälligkeitsdatum und die Zuständigen.',
                '2' => 'Um den Status zu ändern, klicken Sie darauf und wählen einen anderen. Die Änderung wird sofort gespeichert, und die Meldung hat eine Schaltfläche Rückgängig.',
                '3' => 'Um die Zuständigen zu ändern, fahren Sie mit der Maus über die Zeile und klicken auf den kleinen Stift neben den Zuständigen. Haken Sie die Personen an und klicken Sie auf Fertig. Eine Aufgabe behält immer mindestens eine zuständige Person. Der Stift erscheint nur für Personen, die die Aufgabe bearbeiten dürfen.',
            ],
        ],
        'properties-table-v2' => [
            'title' => 'Objektliste ohne seitliches Scrollen',
            'summary' => 'Die Objektliste passt jetzt auf Ihren Bildschirm, mit gebündelten Angaben zu Typ, Vermarktung, Status und Sichtbarkeit.',
            'body' => 'Die Objektliste (Listenansicht) hat sechs Spalten plus Menü statt zehn, sodass Sie nicht mehr seitlich scrollen müssen. Typ und Vermarktungsart teilen sich eine Spalte, Status und Sichtbarkeit eine weitere, und das Projekt steht unter dem Objekt. Die Kachelansicht bleibt unverändert.',
            'guide' => [
                '1' => 'Öffnen Sie Objekte und wählen Sie die Listenansicht. Jede Zeile zeigt das Objekt mit Referenz und Projekt, den Typ mit der Vermarktungsart, den Standort, den Preis sowie den Status mit der Sichtbarkeit.',
                '2' => 'Nutzen Sie die Sortierpfeile in den Spalten Objekt, Preis und Erstellt. Zeilenaktionen finden Sie im Menü am Ende jeder Zeile.',
            ],
        ],
        'agents-table-v2' => [
            'title' => 'Berater-Liste ohne seitliches Scrollen',
            'summary' => 'Die Beraterliste passt jetzt auf Ihren Bildschirm, mit den Kontaktdaten unter dem Namen.',
            'body' => 'Die Beraterliste hat fünf Spalten plus Menü statt sieben, sodass Sie nicht mehr seitlich scrollen müssen. E-Mail und Telefonnummer stehen unter dem Namen des Beraters, und die Kategorie erscheint als Tag.',
            'guide' => [
                '1' => 'Öffnen Sie Berater. Jede Zeile zeigt den Berater mit E-Mail und Telefon, die Kategorie, den Status, die Anzahl der Deals und das Erstellungsdatum.',
                '2' => 'Nutzen Sie die Sortierpfeile neben Berater und Erstellt. Zeilenaktionen finden Sie im Menü am Ende jeder Zeile.',
            ],
        ],
        'offers-table-v2' => [
            'title' => 'Angebotsliste ohne seitliches Scrollen',
            'summary' => 'Die Angebotsliste passt jetzt auf Ihren Bildschirm, mit gebündelten Angaben zu Bauträger, Wert und Nutzung.',
            'body' => 'Die Angebotsliste hat fünf Spalten plus Menü statt neun, sodass Sie nicht mehr seitlich scrollen müssen. Der Bauträger steht unter dem Angebotsnamen, Wert und Obergrenze unter dem Typ, und Einheitentypen und Anwendungen teilen sich die Spalte Nutzung. Anzeigen, Bearbeiten und Löschen finden Sie im Menü am Ende jeder Zeile.',
            'guide' => [
                '1' => 'Öffnen Sie Angebote. Jede Zeile zeigt das Angebot mit Bauträger, den Typ mit Wert und Obergrenze, die Nutzung, den Zeitraum und einen Schalter für Aktiv.',
                '2' => 'Mit dem Schalter schalten Sie ein Angebot ein oder aus. Im Menü am Zeilenende finden Sie Anzeigen, Bearbeiten und Löschen (Löschen nur bei inaktiven Angeboten).',
            ],
        ],
        'developers-table-v2' => [
            'title' => 'Bauträger- und Projekttabellen ohne seitliches Scrollen',
            'summary' => 'Bauprojekte sowie die Projekte und Angebote eines Bauträgers passen jetzt auf Ihren Bildschirm.',
            'body' => 'Die Liste der Bauprojekte hat vier Spalten plus Menü statt acht, die Projekttabelle eines Bauträgers vier und seine Angebotstabelle drei. Standort, Status und Preis stehen gebündelt beim Projekt, die Aktionen im Menü am Ende jeder Zeile.',
            'guide' => [
                '1' => 'Öffnen Sie Objekte und den Reiter Bauprojekte oder öffnen Sie einen Bauträger. Jede Projektzeile zeigt den Namen mit Referenz, den Standort, den Status mit dem Startpreis und den Bestand.',
                '2' => 'Im Menü am Zeilenende können Sie ein Projekt anzeigen, bearbeiten oder das Exposé einrichten. Projekte werden in der Liste der Bauprojekte gelöscht.',
            ],
        ],
        'requests-table-v2' => [
            'title' => 'Anfragelisten ohne seitliches Scrollen',
            'summary' => 'Verfügbarkeits-, Bearbeitungs- und Veröffentlichungsanfragen passen jetzt auf Ihren Bildschirm, mit Freigeben und Ablehnen als Schaltflächen.',
            'body' => 'Die drei Anfragelisten haben vier Spalten plus Aktionsschaltflächen statt sieben. Anfragender und zuständiger Berater teilen sich eine Zelle, Status und Datum eine weitere, und Details anzeigen finden Sie im Menü am Zeilenende. Freigeben und Ablehnen (bei Veröffentlichungsanfragen Zurückweisen) bleiben Schaltflächen in Zeilen, die Sie beantworten können.',
            'guide' => [
                '1' => 'Öffnen Sie unter Objekte die Verfügbarkeitsanfragen, Bearbeitungsanfragen oder Veröffentlichungsanfragen. Jede Zeile zeigt das Objekt, die Berater, die Nachricht sowie den Status mit Datum.',
                '2' => 'Klicken Sie bei einer offenen Anfrage auf Freigeben oder Ablehnen. Über das Menü am Zeilenende sehen Sie die vollständige Anfrage.',
            ],
        ],
        'crm-events-table-v2' => [
            'title' => 'CRM-Ereignisprotokoll ohne seitliches Scrollen',
            'summary' => 'Das CRM-Ereignisprotokoll passt jetzt auf Ihren Bildschirm, mit zusammengehörigen Angaben in einer Zelle.',
            'body' => 'Das CRM-Ereignisprotokoll hat fünf statt neun Spalten. Der Ereignisname steht mit seiner Nachricht zusammen, die Herkunft mit der Quelle, die Richtung mit dem Status und der Benutzer mit dem betroffenen Datensatz. Das Sortieren nach Zeitpunkt funktioniert weiterhin.',
            'guide' => [
                '1' => 'Öffnen Sie CRM-Ereignisse. Jede Zeile zeigt das Ereignis mit Nachricht, Herkunft und Quelle, Richtung und Status, den Benutzer mit dem Datensatz und den Zeitpunkt.',
                '2' => 'Klicken Sie auf die Spalte Zeitpunkt, um zu sortieren, und fahren Sie über die Zeit, um das genaue Datum zu sehen.',
            ],
        ],
        'reports-table-v2' => [
            'title' => 'Gespeicherte Zusammenfassungen und Standorte ohne seitliches Scrollen',
            'summary' => 'Gespeicherte KI-Zusammenfassungen und Projektstandorte passen jetzt auf Ihren Bildschirm.',
            'body' => 'Gespeicherte KI-Zusammenfassungen haben drei Spalten plus Menü statt fünf, mit Autor und Datum zusammen sowie Anzeigen und Löschen im Menü. Projektstandorte haben drei Spalten plus Menü statt sieben: Das Land behält seine eigene Spalte, und die Anzahl der Attraktionen, der Infrastruktur und der Flughäfen steht unter dem Standortnamen.',
            'guide' => [
                '1' => 'Öffnen Sie Berichte und dann Gespeicherte KI-Zusammenfassungen, oder öffnen Sie Projektstandorte. Jede Zeile zeigt die wichtigsten Angaben gebündelt.',
                '2' => 'Im Menü am Zeilenende finden Sie bei einer Zusammenfassung Anzeigen und Löschen, bei einem Standort Bearbeiten und Löschen.',
            ],
        ],
        'tab-tables-v2' => [
            'title' => 'Deal- und Lead-Reiter ohne seitliches Scrollen',
            'summary' => 'Die Tabellen in den Deal-, Lead- und Berater-Seiten passen jetzt auf Ihren Bildschirm.',
            'body' => 'Die Tabellen in den Reitern Nachfassen, Angebote, Verlauf, DSGVO, Empfehlungen und Rabatte eines Deals, den Reitern Nachfassen und Deals eines Leads sowie dem Reiter Deals eines Beraters haben jetzt weniger Spalten, sodass Sie nicht mehr seitlich scrollen müssen. Zusammengehörige Angaben stehen beieinander, etwa die Terminart unter dem Datum, das Ausstellungsdatum unter der Angebotsnummer und der Benutzer mit dem Datum im Verlauf.',
            'guide' => [
                '1' => 'Öffnen Sie einen Deal, Lead oder Berater und wechseln Sie in einen der Reiter. Jede Zeile bündelt zusammengehörige Angaben in einer Zelle.',
                '2' => 'Zeilenaktionen finden Sie im Menü am Zeilenende, und der Link zum Beitreten bleibt bei Terminen sichtbar.',
            ],
        ],
        'mlm-tables-v2' => [
            'title' => 'MLM-Tabellen ohne seitliches Scrollen',
            'summary' => 'Die MLM-Tabellen für Admins und Berater passen jetzt auf Ihren Bildschirm.',
            'body' => 'Provisionsbuch, Berater-Kennzahlen, Zyklen, Stufen, Stufenregeln und Stufenverlauf auf der Admin-Seite sowie Meine Provisionen, Meine Deals, Mein Netzwerk, Einladungen und Meine Stufe auf der Berater-Seite haben jetzt weniger Spalten, sodass Sie nicht mehr seitlich scrollen müssen. Zusammengehörige Angaben stehen beieinander, etwa Art und Stufe, Betrag und Prozentsatz oder Status und Datum.',
            'guide' => [
                '1' => 'Öffnen Sie den MLM-Bereich. Jede Zeile bündelt zusammengehörige Angaben in einer Zelle.',
                '2' => 'Zeilenaktionen finden Sie im Menü am Zeilenende, und Beträge bleiben rechtsbündig.',
            ],
        ],
        'zoom-meetings-from-crm' => [
            'title' => 'Zoom-Meetings werden für Sie erstellt',
            'summary' => 'Lassen Sie den Zoom-Link leer, und das CRM erstellt das Meeting in Ihrem Zoom-Konto.',
            'body' => 'Wenn Sie ein Zoom-Meeting planen, müssen Sie es nicht mehr in Zoom anlegen und den Link einfügen. Verbinden Sie Zoom einmal im Integrations Hub: Das CRM erstellt das Meeting, lädt die Gäste ein und trägt den Beitrittslink ein. Änderungen und Absagen werden ebenfalls an Zoom gesendet.',
            'guide' => [
                '1' => 'Öffnen Sie den Integrations Hub über das CRM-Menü und verbinden Sie Zoom.',
                '2' => 'Planen Sie ein Meeting, wählen Sie Zoom und lassen Sie den Meeting-Link leer.',
                '3' => 'Speichern Sie. Der Beitrittslink erscheint am Meeting, sobald Zoom es erstellt hat. Sie können weiterhin Ihren eigenen Zoom-Link einfügen.',
            ],
        ],
        'deal-lead-search' => [
            'title' => 'Jeden Lead im Deal finden',
            'summary' => 'Das Lead-Feld in den Deal-Formularen durchsucht jetzt alle Leads, auf die Sie Zugriff haben.',
            'body' => 'Geben Sie beim Anlegen oder Bearbeiten eines Deals einen Namen, eine E-Mail, eine Telefonnummer oder eine Firma ein, um den Lead zu finden, egal wann er angelegt wurde. Sie sehen nur Leads, auf die Sie Zugriff haben.',
            'guide' => [
                '1' => 'Öffnen Sie Deals und legen Sie einen neuen Deal an oder bearbeiten Sie einen vorhandenen.',
                '2' => 'Geben Sie im Lead-Feld einen Teil des Namens, der E-Mail, der Telefonnummer oder der Firma ein und wählen Sie den Lead aus.',
            ],
        ],
        'qualification-deal-mapping' => [
            'title' => 'Anrufantworten in Deals speichern',
            'summary' => 'Antworten aus einem Qualifizierungsanruf füllen jetzt auch Deal-Felder, nicht nur Lead-Felder.',
            'body' => 'Antworten aus einem Qualifizierungsanruf können bei Anrufende in allen offenen Deals des Leads gespeichert werden, beim Erstellen in neuen Deals oder in beiden Fällen, sodass niemand sie doppelt eintippt. Mit In Deals speichern können Sie einen beendeten Anruf auch selbst speichern: Wählen Sie die Deals und sehen Sie vorher, was sich ändert. Das funktioniert, sobald Regeln für das Skript eingerichtet sind.',
            'guide' => [
                '1' => 'Öffnen Sie einen Lead, gehen Sie zum Tab Qualifizierung und öffnen Sie einen beendeten Anruf.',
                '2' => 'Klicken Sie auf In Deals speichern, wählen Sie einen oder mehrere Deals, prüfen Sie die Änderungen und speichern Sie.',
                '3' => 'Zum Einrichten der Regeln benötigen Sie die Berechtigung für die Skriptzuordnung: Öffnen Sie die Feldzuordnung für Qualifizierungsskripte, wählen Sie ein Skript und öffnen Sie den Tab Deal-Felder.',
                '4' => 'Klicken Sie auf Regel hinzufügen und wählen Sie Alle Pipelines oder die gewünschten Pipelines.',
                '5' => 'Legen Sie fest, wann gespeichert wird, wählen Sie für jede Frage ein Deal-Feld und speichern Sie die Zuordnung.',
            ],
        ],
        'softphone-call-bar' => [
            'title' => 'Während eines Anrufs weiterarbeiten',
            'summary' => 'Das Anruffenster lässt sich jetzt zu einer schmalen Leiste verkleinern.',
            'body' => 'Minimieren Sie das Anruffenster, um die Seite dahinter zu sehen. Die Leiste zeigt, mit wem und wie lange Sie sprechen; Stummschalten und Beenden sind einen Klick entfernt. Ihr nächster Anruf öffnet sich in diesem Browser so, wie Sie die Ansicht zuletzt verwendet haben.',
            'guide' => [
                '1' => 'Klicken Sie während eines Anrufs oben rechts im Anruffenster auf die Schaltfläche zum Minimieren.',
                '2' => 'Schalten Sie den Anruf in der Leiste stumm oder beenden Sie ihn.',
                '3' => 'Klicken Sie in der Leiste auf den Namen, um das ganze Anruffenster wieder zu öffnen.',
            ],
        ],
    ],
];
