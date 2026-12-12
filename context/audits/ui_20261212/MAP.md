# Карта PHP и состояний · 12.12.2026

Корень /local/ustar/. Включены и служебные точки. Числа после HTTP — разница ширины документа и окна при 1366, 820, 390, 320. Прочерк — нет прогона. 200 не гарантирует отображение содержимого. Ограничения и шаблоны найдены статически в самом файле, косвенные вызовы могут отличаться.

|Файл|Шаблоны / прямые проверки|Админ до|После|Пользователь до|После|
|---|---|---|---|---|---|
|achievements.php|achievements, local/ustar:use, login|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|
|activity_launch.php|local/ustar:use, login|—|—|—|—|
|adaptation.php|adaptation, local/ustar:use, login, POST|404|404|—|—|
|adaptation_control.php|adaptation_control, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|admin_feed_roles.php|login, POST|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|admin_user_history_reset.php||200 / 0,0,22,22|200 / 0,0,0,0|—|—|
|app_icon.php||—|—|—|—|
|app_manifest.php||—|—|—|—|
|app_offline.php||200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|app_worker.php||—|—|—|—|
|assessment_remediation_authorize.php|login, POST|—|—|—|—|
|assessment_remediation_launch.php|local/ustar:use, login|—|—|—|—|
|assessment_studio.php|login, POST|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|board_api.php|login|—|—|—|—|
|brand.php|brand, brand_studio, local/ustar:admin, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|brand_asset.php||—|—|—|—|
|catalog.php|catalog, catalog_locked, local/ustar:managecatalog, local/ustar:use, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|
|catalog_exam.php|login|—|—|—|—|
|checklist_studio.php|checklist_studio, local/ustar:admin, local/ustar:hrmanage, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|checklists.php|local/ustar:use, login, POST|200 → tasks / 0,0,0,0|200 → tasks / 0,0,0,0|200 → tasks / 0,0,0,0|200 → tasks / 0,0,0,0|
|competition_studio.php|competition_studio, local/ustar:managecompetition, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|connect.php|connect, login, POST|403|403|403|403|
|connect_bot_confirm.php|login, POST|—|—|—|—|
|connect_bridge.php||—|—|—|—|
|continue.php|local/ustar:use, login|—|—|—|—|
|course_launch.php|local/ustar:use, login|—|—|—|—|
|course_studio.php|login|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|course_studio_api.php|POST|—|—|—|—|
|development_assessment.php|development_assessment, local/ustar:developmentanalytics, local/ustar:use, login, POST|—|—|—|—|
|development_assessments.php|development_assessments, local/ustar:developmentanalytics, login|200 / 0,0,0,0|200 / 0,0,0,0|404|404|
|executive.php|executive, local/ustar:executive, login|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|feed.php|local/ustar:feedpublishacademy, local/ustar:feedsetaudience, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|
|feed_admin.php|login, POST|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|feed_external_content.php|login|—|—|—|—|
|feed_people.php|login|—|—|—|—|
|feed_reaction.php|login, POST|—|—|—|—|
|forced_retraining.php|forced_retraining, local/ustar:use, local/ustar:viewteam, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|forced_retraining_launch.php|local/ustar:use, login|—|—|—|—|
|game.php|game, local/ustar:use, login, POST|—|—|—|—|
|game_studio.php|game_studio, local/ustar:admin, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|games.php|games, local/ustar:use, login|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|
|grade_ladders.php|login, POST|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|grade_rules.php|local/ustar:hrmanage, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|grades.php|local/ustar:use, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|
|guide.php|local/ustar:use, login|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|
|home.php|home, learning_path, local/ustar:developmentanalytics, local/ustar:executive, local/ustar:viewteam, login|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|
|home_layout.php|local/ustar:use, login, POST|—|—|—|—|
|hr.php|hr_people, local/ustar:admin, local/ustar:hr, local/ustar:hrmanage, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|hr_quiz_attempt.php|hr_quiz_attempt, login, POST|—|—|—|—|
|hr_quiz_grading.php|hr_quiz_grading, login|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|knowledge.php|knowledge, login, POST|200 → materials / 0,0,0,0|200 → materials / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|
|learning.php|learning_path, local/ustar:admin, local/ustar:hr, local/ustar:use, login|404|404|404|404|
|legacy.php|local/ustar:admin, local/ustar:legacyui, login|—|—|—|—|
|lib.php|local/ustar:admin, local/ustar:use, login|—|—|—|—|
|material.php|login|—|—|—|—|
|material_ack_export.php|local/ustar:hr, login|—|—|—|—|
|material_bulk.php|local/ustar:admin, local/ustar:hrmanage, login|—|—|—|—|
|material_create.php|local/ustar:admin, local/ustar:hrmanage, login|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|material_player.php|local/ustar:hrmanage, login, POST|—|—|—|—|
|material_version.php|local/ustar:admin, local/ustar:hrmanage, login|—|—|—|—|
|material_version_action.php|local/ustar:admin, local/ustar:hrmanage, login|—|—|—|—|
|materials.php|local/ustar:admin, local/ustar:hr, local/ustar:hrmanage, material_manage, materials, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|materials_studio.php|local/ustar:hrmanage, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|messages.php|local/ustar:use, messages, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|
|messages_api.php|local/ustar:use, messages_thread, login, POST|—|—|—|—|
|notebook.php|local/ustar:use, notebook, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|
|notifications.php|local/ustar:use, notifications, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|
|open.php|login, POST|—|—|—|—|
|operations.php|local/ustar:admin, local/ustar:hr, local/ustar:hrmanage, local/ustar:managecompetition, operations, login|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|organization_settings.php|login, POST|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|positions.php|local/ustar:admin, local/ustar:hr, local/ustar:hrmanage, positions, positions_catalog, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|profile.php|local/ustar:use, profile, login, POST|404|404|200 / 0,0,0,0|200 / 0,0,0,0|
|profile_settings.php|local/ustar:use, login|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|
|public_branding.php||—|—|—|—|
|register.php|register, POST|—|—|—|—|
|reward_control.php|reward_conditions, login, POST|404|404|—|—|
|route.php|local/ustar:admin, local/ustar:hrmanage, local/ustar:use, route, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|
|route_career.php|local/ustar:use, route_career, login, POST|404|404|200 / 0,0,0,0|200 / 0,0,0,0|
|route_intro_transfer.php|local/ustar:hrmanage, login, POST|—|—|—|—|
|route_next.php|local/ustar:use, login|—|—|—|—|
|route_profile_reveal.php|local/ustar:use, profile_reveal, login, POST|—|—|—|—|
|route_role_quiz.php|local/ustar:use, role_quiz, login, POST|—|—|—|—|
|route_studio.php|route_studio, login, POST|200 / 82,628,0,0|200 / 0,0,0,0|—|—|
|route_team.php|local/ustar:use, team_route, login|—|—|—|—|
|route_team_quiz.php|local/ustar:use, team_quiz, login, POST|—|—|—|—|
|route_tester.php|route_tester, login, POST|404|404|—|—|
|route_tester_enter.php||—|—|—|—|
|route_tester_exit.php|login|—|—|—|—|
|scorm_launch.php|local/ustar:use, login|—|—|—|—|
|scorm_route_status.php|local/ustar:use, login, POST|—|—|—|—|
|search_api.php|local/ustar:use, login|—|—|—|—|
|settings.php||—|—|—|—|
|staffing.php|local/ustar:approveregistration, local/ustar:hrmanage, local/ustar:use, local/ustar:viewteam, staffing, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|—|—|
|stage6_status.php|local/ustar:hr, login|—|—|—|—|
|studio_scorm_preview.php|local/ustar:hrmanage, login|—|—|—|—|
|task_workspace.php|local/ustar:viewteam, POST|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|
|tasks.php|checklists, local/ustar:use, login, POST|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|
|team.php|local/ustar:executive, local/ustar:use, team, login|200 / 0,0,0,28|200 / 0,0,0,0|200 / 0,0,0,0|200 / 0,0,0,0|
|team_learning.php|local/ustar:use, team_learning, login|404|404|—|—|
|user_prefs.php|local/ustar:use, login, POST|—|—|—|—|
|version.php||—|—|—|—|
|view.php|content_view, local/ustar:use, login, POST|—|—|—|—|
|view_as.php|local/ustar:viewas, view_as, login, POST|200 / 0,0,0,4|200 / 0,0,0,0|—|—|
|workspace.php|local/ustar:hr, local/ustar:use, login|200 → team / 0,0,0,28|200 → team / 0,0,0,0|—|—|

## moodle/local/ustar

|Mustache|Условные секции и повторы|Диалоги, details, формы|
|---|---|---|
|achievements.mustache|avatarurl, badges, coinhistory, current, currentrank, hasbadges, hascoindebt, hascoinhistory, hascompetition, hasrankrows, hastop, positive, rankrows, sharedplace, top|0, 0, 0|
|adaptation.mustache|action, cancomplete, canfill, canfinaldecide, canfinalfill, completed, dailycomplete, dailymode, employee, escalated, finalmode, hasmanagerissues, hasother, hasotherfinal, hasown, hasownfinal, isoverdue, manager, managerissues, other, otherfinal, overduereason, own, ownfinal|0, 0, 4|
|adaptation_control.mustache|action, cancelled, cases, critical, cycles, days, detail, employee, employeefinal, escalated, hascases, hascycles, hasdays, hasdetail, hasemployee, hasemployeefinal, hasmanager, hasmanagerfinal, hasworkdate, isincontrol, isopen, manager, managerfinal, profileurl, warning|0, 0, 3|
|adaptation_reset.mustache|canreset|0, 1, 1|
|brand.mustache|contrasterror, current, iscustom, presets, saved, selected|0, 0, 2|
|business_orgchart.mustache|assistants, blocks, departments, empty, executives, expanded, groups, hasassistants, hasdepartments, hasexecutives, hasgroups, hasheads, hasleaders, hasmembers, heads, isdirect, leaders, members, orgchart, people|0, 2, 0|
|business_orgchart_person.mustache|avatarurl, canlearn, ishead, isme|0, 0, 0|
|career_grades.mustache|boundladder, criteria, current, gradeeligible, grades, hasgrade, haskpi, kpi, note, pay, period|0, 1, 0|
|catalog.mustache|breadcrumbs, canmanage, detail.attrs, detail.descriptionhtml, detail.hasattrs, detail.hasimage, detail.hassource, detail.sku, detail.sourcefilename, detail.summary, editoropen, hasbreadcrumbs, hasdetail, hasimage, hasitems, isfolder, items, searching, sku, stats.assessments, summary|0, 0, 1|
|catalog_exam.mustache|blocked, context, first, hasimage, hasresult, hasscormurl, last, needscorm, notreachable, options, passed, questions, resultfailed, resultlocked, resultpassed, showexam|0, 0, 1|
|catalog_locked.mustache||0, 0, 0|
|checklist_studio.mustache|active, completed, current, hasdraft, hasrecent, isnew, items, positionoptions, published, recent, recurrenceoptions, saved, selected|0, 0, 2|
|checklists.mustache|canedit, canstudio, checked, checklists, complete, current, haschecklists, hasfinal, items, legacy, sections, selected, selectedid|0, 0, 2|
|competition_studio.mustache|canclose, courselearning, departments, errors, form, game, haserrors, hasrows, hasscores, id, is_closed, is_draft, learning, routelearning, rows, saved, scorelimit, scores, selected|0, 0, 3|
|connect.mustache|acknowledged, categories, challenge, chat_link, claimed, confirmed, deliveries, enabled, error, haslinks, launch_url, linked, links, next_label, preferences, preferences_saved, selected, severities|0, 0, 5|
|content_view.mustache|acked, ackrequired, hasdocxpreview, hasroutecontext, hassummary, isgeneric, ishtml, isimage, ispdf, isvideo, needsack|0, 0, 1|
|development_assessment.mustache|canstart, canviewanalytics, hasresult, isself, options, questions, saved|0, 1, 1|
|development_assessments.mustache|haspeople, people|0, 0, 0|
|executive.mustache|departments, hastopgaps, qualcomplete, qualificationunknown, qualincomplete, topgaps, unconfiguredstandards, unverifiedskills|0, 0, 0|
|forced_retraining.mustache|active, assignedok, cancelledok, department, hasactive, hasselected, hastargets, hastopics, selected, selected.department, targets, topics|0, 0, 3|
|game.mustache|correct, hasquestion, hasresult, imageUrl, options, question, result|0, 0, 1|
|game_studio.mustache|active, correct0, correct1, correct2, correct3, current, departmentoptions, existing, formerrors, games, hasImage, haserrors, hasgames, hasplayurl, isnew, questionslots, saved, selected, typeoptions|0, 0, 1|
|games.mustache|games, hasgames|0, 0, 0|
|home.mustache|activecourses, canpersonalize, careersteps, connector, development, donecourses, evidenceconfigured, evidenceitems, failed, guidedlearning, hasactive, hasactivity, hascareer, hascategory, hasdepartment, hasdevelopmentanalytics, hasdevelopmentassessment, hasdone, hasexecutive, hashomenext, haslearning, haslearningcoverage, hasnew, hasnextactivity, hasnextcourse, hasnextposition, hasposition, hasprogress, hasskills, hasteam, hasvalidity, hidden, homeextras, homenext, iscurrent, isfuture, ispast, istopposition, measurable, newcourses, nextcourse, satisfied, skills, viewcareer, viewhome, viewknowledge, viewlearning|0, 1, 0|
|hr_people.mustache|accounttypeoptions, acked, active, assignmentcourses, canassess, canedit, careergrades, departmentoptions, draft, editor, gap, hasacktime, hasassessment, hasassignments, hasdepartment, haseditor, hasgrade, hashistory, hasnext, haspeople, hasprofile, hassources, history, identity.participates, isedit, isnew, knowledge.assigned, knowledge.items, nextpeopleurl, pending, people, positionoptions, previouspeopleurl, profile, protected, published, satisfied, selected, skills.items, skills.required, sources, statusoptions, suspended, url, user.suspended|0, 3, 4|
|hr_quiz_attempt.mustache|autocorrect, autopartial, autowrong, graded, haspending, isautograded, ismanuallygraded, needgrading, notificationpending, questions|0, 0, 1|
|hr_quiz_grading.mustache|assessmentescalations, assessments, canhrdauthorize, hasassessmentescalations, hasassessments, history, ispending|0, 1, 1|
|knowledge.mustache|actionmaterials, categoryfilters, categoryshortcuts, feedfiles, hasactionmaterials, hasactivefilters, hascategoryshortcuts, hasfeedfiles, hasmaterials, hasmorefeedfiles, hasrecentmaterials, hasregularmaterials, recentmaterials, regularmaterials, selected, typefilters|0, 0, 2|
|knowledge_card.mustache|acked, fresh, hascategory, hassummary, needsack, updatedlabel|0, 0, 0|
|learning_path.mustache|canlaunch, completed, done, draft, failed, fallback, hasnext, hassection, hassteps, next, path, published, steps|0, 0, 0|
|material_manage.mustache|accessall, accesscustom, ackdonepeople, ackpendingpeople, ackrequired, activityhidden, canmanage, cannewversion, canopen, canopenstudio, categoryoptions, coursehidden, current, departmentoptions, detail, duplicate, folderoptions, hasackdone, hasackpending, hasackpeople, hasackreport, hasacktime, haschangenote, hasdepartment, hasdetail, hasdraftversion, hasfile, hasversions, isarchived, isdraft, ismoodle, ispublished, isustarfile, positionoptions, selected, versionhistory|0, 0, 8|
|materials.mustache|activityhidden, breadcrumbs, candelete, canmanage, canmove, canopenstudio, coursehidden, current, duplicate, filename, folderoptions, gap, hasactivefilters, hasmaterials, haspagination, hasparent, iscurrent, isfolder, ismoodle, materials, pagination, selected, statusoptions, summary, typefilters|0, 3, 5|
|messages.mustache|available, cancreate, canmanage, cansend, conversations, current, hasconversations, hascurrent, hasmorechats, haspreviouschats, hassearchresults, hasunread, isgroup, members, notice, removable, searched, searcherror, searchresults|0, 2, 7|
|messages_thread.mustache|attachments, audio, hasmessages, hasolder, image, isolder, messages, mine, video|0, 0, 0|
|notebook.mustache|active, all, createopen, done, editopen, files, hasnotes, image, next, notes, notice, open, previous|0, 3, 5|
|notifications.mustache|acknowledged, acktime, canack, hasnotifications, hasunread, hasurl, notifications, read, unread|0, 0, 3|
|operations.mustache|cancontrolrewards, compliancepeople, hasadaptationcontrol, hasbrand, hascheckliststudio, hascompetitionstudio, hascompliancepeople, hasgamestudio, haslearningpeople, haspositions, hasroutes, hasskillpeople, learningpeople, skillpeople|0, 0, 0|
|positions.mustache|active, application, application.hashistory, application.history, canmanage, canpublishstandard, careergrades, careertargets, changes, draft, evidence, haschanges, hasevidence, hasgrade, hasknowledge, hasladder, haslearning, hasmissing, hasnext, haspendingchanges, hasrequiredskills, hasrequirements, hasselectedskill, hasskills, hasvalidity, ladder, learningcourses, leveloptions, mandatoryknowledge, missing, position, positions, published, required, requiredskilloptions, selected, shared, showapplication, showgrades, showgraph, showlearning, showoverview, showrequirements, skills, sourceoptions, specific, standardpublished, tabs, typeoptions|0, 2, 6|
|positions_catalog.mustache|canmanage, departments, hasnext, haspositions, hasprevious, positions, published, selected|0, 0, 1|
|profile.mustache|avatarurl, badges, cancontrolrewards, employmentpending, hasbadges, haslearning, hasnext, haspersonalgrade, hasposition, hasskills, learningitems, registrationdepartments, registrationrejected, registrationrequested, satisfied, skillitems|0, 0, 1|
|profile_reveal.mustache|hasresult, hasscores, noresult, notreachable, previewmode, reachable, recorded, scoreitems, secondarytitle, submittedlabel|0, 0, 1|
|register.mustache|departments, error, errors.departmentid, errors.email, errors.firstname, errors.lastname, errors.password, errors.passwordconfirm, errors.username, selected|0, 0, 1|
|reward_conditions.mustache|active, departments, hasconditions, people, positions, rows|0, 2, 2|
|role_quiz.mustache|correct, hasmatrix, hasposition, incorrect, levelquestions, notpassed, options, passed, previewmode, recorded, selected, setcorrect, setincorrect, skillchoices, submitted|0, 0, 1|
|route.mustache|adaptation, assessmentawaiting, assessmentexhausted, assessmenthasstats, assessmenthrdreview, assessmentmanagerreview, assessmentremediation, assessmentreopened, attemptsexhausted, autmode, autoreturned, awaitingfinal, blocked, canfill, canfinalfill, canlaunch, canrequest, continueerror, currentpoint, developedskills, done, eligible, escalated, failed, forcedretraining, gradecard, graderequested, hasadaptation, hascurrentpoint, hasdevelopedskills, hasfirstmissing, hasforcedretraining, hasgradecard, hasposition, hasremaining, hasroute, hassummary, hastrigger, inherited, iselevated, manualmode, materialdone, noroute, pending, points, positions, previewing, requirements, rewardsenabled, route, route.currentpoint.pendingsync, routeerror, satisfied, selected, sequencecomplete, sequencerunning|0, 0, 3|
|route_career.mustache|careergrades, hasnext, hasnextskills, hasposition, hasprevious, hasskills, hassources, nextskills, previewmode, recorded, retailgrades, satisfied, skills, sources, url|0, 0, 1|
|route_studio.mustache|ackselected, activityoptions, addcontentoptions, allselected, archived, assessmentoptions, attached, canedit, caneditroute, canmove, canoverride, canpreview, canreorder, canrevert, canupload, contentoptions, courseoptions, draft, draftselected, editing, expiryselected, familyoptions, familyselected, familytabs, haspoints, hasrequirements, hasscopeproposal, hassummary, hasversiondiff, hasversiondiffadded, hasversiondiffremoved, isinherited, isoverride, isparent, keepselected, latest, manualselected, nativeoptions, noroute, openselected, points, positions, primaryskills, published, publishedselected, requirements, route, routeexists, saved, selected, skilloptions, versiondiffadded, versiondiffremoved, versiondiffrows|0, 1, 7|
|route_tester.mustache|closed, departments, haspositions, positions, sandboxexists|0, 0, 2|
|staffing.mustache|adaptation, awaitingfinal, canapprove, canassignadaptation, canfinaldecide, canfinalfill, canmanagerfill, canreview, departmentpositions, employees, escalated, hasadaptation, hascomment, hasemployees, hasreason, hasrequests, hasreviewcomment, hasreviewer, ishire, ishr, ismanager, isregistration, isterminate, positions, requests, selected|0, 1, 5|
|team.mustache|assessmentalerts, avatarurl, canapprovegrades, canforceretraining, cangradeassessments, canmanagerauthorize, canviewdepartmentlearning, hasassessmentalerts, hasexecutive, haslearningpeople, ishead, learningallselected, learningfilteractive, learningfilters, learningpeople, selected|0, 0, 2|
|team_hierarchy.mustache|departmentpeople, hasavatar, hasdepartmentpeople, hasleaders, haspeers, hasreports, leaders, leadersfallback, me, peers, reports|0, 0, 0|
|team_learning.mustache|assessments, avatarurl, current, cutofflabel, error, future, hasassessments, hascurrent, hasfuture, hashistory, haspassed, history, historylimited, passed, person, snapshot, workflow|0, 1, 0|
|team_quiz.mustache|avatarurl, correct, hasquestions, incorrect, notpassed, options, passed, previewmode, questions, recorded, selected, submitted|0, 0, 1|
|team_route.mustache||0, 0, 0|
|view_as.mustache|canroutetester, positions, selected|0, 0, 1|

## moodle/theme/ustar

|Mustache|Условные секции и повторы|Диалоги, details, формы|
|---|---|---|
|login.mustache|js, runtimebrandcss, signupenabled|0, 0, 0|
|shell.mustache|active, activityruntime, brandcss, canapprovegrades, canlegacy, canviewas, guiderole, hasmessagecount, hasnotificationcount, isadmin, mobilenavitems, navitems, viewasactive|1, 0, 0|

## Внешние для плагина ссылки Moodle из PHP

Статические ссылки, требуют отдельной проверки.

- /course/lib.php
- /course/modlib.php
- /course/view.php
- /login/index.php
- /login/logout.php
- /message/index.php
- /mod/book/view.php
- /mod/folder/view.php
- /mod/page/view.php
- /mod/quiz/lib.php
- /mod/quiz/locallib.php
- /mod/quiz/review.php
- /mod/resource/view.php
- /mod/scorm/lib.php
- /mod/scorm/locallib.php
- /mod/scorm/player.php
- /mod/scorm/view.php
- /user/lib.php
