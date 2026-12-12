<?php
/*
 * Student profiles — a simple static page. No database, no admin panel.
 *
 *   student-profile.php                                  → all students
 *   student-profile.php?student=<name>-<id>              → one student's profile (page title = their name)
 *   student-profile.php?cv=<name>-<id>                   → their CV PDF, shown in the browser
 *   student-profile.php?cv=<name>-<id>&download=1        → their CV PDF, downloaded
 *
 * HOW TO ADD OR EDIT A STUDENT
 *   1. Put the CV PDF in storage/student-cv/   (that folder is blocked from the web; the PDF is only served by this page)
 *   2. Put the photo in assets/images/students/
 *   3. Add an entry to $STUDENTS below. 'id' must be unique — it is part of the address.
 *      Any list you leave empty ([]) simply hides that section.
 *
 * This page is private: it is not linked from anywhere on the site and tells search engines not to index it.
 *
 * CONTACT DETAILS: phone numbers and emails are shown masked (98765XXXXX) and the CV is hidden. Visitors press
 * "Need details" and fill in a short form; it is emailed to ENQUIRY_TO using the portal's SMTP settings (config/env.php → 'mail').
 */
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';   // config, sessions, rate limits, h()
require __DIR__ . '/lib/mailer.php';      // send_mail() over SMTP

const SHOW_CV = false;                    // false = CV hidden (no view/download); change to true to show it again
const ENQUIRY_TO = 'digital@gnc.edu.in';  // where "Need details" requests are sent
const CV_DIR = __DIR__ . '/storage/student-cv/';
const CBCAT_RATE = '17%';        // CBCAT selection rate shown in the green banner and the list-page intro
const CBCAT_CANDIDATES = 147;   // 25 qualified students ÷ 147 candidates = 17%
const PASSPORT_DIR = __DIR__ . '/storage/student-passport/';   // passport PDFs (blocked from the web, served by this page)

/*
 * VIDEO: every student shows DEMO_VIDEO until you give them their own.
 * To add a real one, put the file in assets/videos/students/ and add to that student:
 *     'video' => 'assets/videos/students/bhakti.mp4',
 * (A YouTube link also works: 'video' => 'https://www.youtube.com/watch?v=XXXXXXXXXXX')
 */
const SHOW_VIDEO = false; // video section is hidden for now — change to true to show it again
const DEMO_VIDEO ='https://interactive-examples.mdn.mozilla.net/media/cc0-videos/flower.mp4'; // free (CC0) sample clip

/*
 * PASSPORT: add 'passport' => '<file>.pdf' to a student (file in storage/student-passport/) and their
 * profile shows it as a book you can page through.
 */

$STUDENTS = [
    [
        'id' => 12, 'name' => 'Aishwarya Shukla', 'photo' => 'aishwarya-shukla.jpg', 'cv' => 'Aishwarya-Shukla-CV.pdf',
        'passport' => 'Aishwarya-Shukla-Passport.pdf',
        'program' => 'BPT', 'headline' => 'BPT Student (Global)',
        'phone' => '', 'email' => '', 'location' => '',
        'summary' => 'BPT (Global) student with a strong orientation towards patient care and rehabilitation. Brings good communication, teamwork and presentation skills, along with adaptability and a willingness to keep learning.',
        'education' => [
            ['BPT (Global)', '', 'Currently pursuing', ''],
            ['12th — Senior Secondary (PCB: Physics, Chemistry, Biology)', 'Dr. Brij Kishori Dubey Memorial School, Saket Nagar, Kanpur, Uttar Pradesh', '', '84%'],
            ['10th — Secondary', 'Dr. Brij Kishori Dubey Memorial School, Saket Nagar, Kanpur, Uttar Pradesh', '', '79%'],
        ],
        'achievements' => [
            ['CBCAT Qualifier — Highly competitive selection', ['17% of 147 candidates were selected in the CBCAT examination. Aishwarya qualified.', 'Demonstrated strong aptitude and preparation under competitive conditions.']],
        ],
        'certifications' => [['Cybersecurity in Healthcare', 'Simplilearn SkillUP · 8 October 2026'], ['AI Applications in Healthcare', 'Simplilearn SkillUP · 8 October 2026']],
        'skills' => ['Communication & interpersonal skills', 'Teamwork & cooperation', 'Personal presentation & public speaking', 'Basic computer skills', 'Time management', 'Adaptability & willingness to learn'],
        'languages' => ['Hindi', 'English', 'German'],
        'interests' => ['Patient care', 'Rehabilitation'],
        'activities' => [],
        'personal' => ['Age' => '21 years'],
    ],
    [
        'id' => 13, 'name' => 'Anjal Rakhal', 'photo' => 'anjal-rakhal.jpg', 'cv' => 'Anjal-Rakhal-CV.pdf',
        'passport' => 'Anjal-Rakhal-Passport.pdf',
        'program' => 'GNM', 'headline' => 'GNM Nursing Student · General Nursing & Midwifery',
        'phone' => '8679991408', 'email' => 'rakhalanjal@gmail.com', 'location' => 'Sulva Line, Ghanghora, Milan Chowk, Dehradun, Uttarakhand',
        'summary' => 'Motivated and compassionate General Nursing and Midwifery (GNM) 1st-year student at Guru Nanak College, Dehradun, with a strong interest in patient care and clinical nursing practice. Aspires to become a proficient and dedicated nursing professional, combining foundational healthcare knowledge with compassionate bedside support. Eager to gain practical clinical experience, enhance nursing skills, and contribute to improving patients’ recovery, health, and overall well-being.',
        'education' => [
            ['GNM (General Nursing & Midwifery) — 1st Year', 'Guru Nanak College, Dehradun', 'Batch 2026 – 2029 · Pursuing', ''],
            ['Class XII — CBSE', 'Army Public School (APS), Birpur', '', ''],
            ['Class X — Nepal SEE', '', '', ''],
        ],
        'achievements' => [
            ['CBCAT Qualifier', ['Qualified the CBCAT examination, in which only 17% of the 147 candidates were selected.']],
            ['Academic & Clinical Foundation — GNM Nursing Programme, 1st Year', ['Building foundational knowledge in Anatomy, Physiology, Microbiology, and Fundamentals of Nursing.', 'Learning essential nursing procedures, patient hygiene, vital signs recording, and safety protocols.', 'Demonstrating strong dedication, discipline, and enthusiasm toward healthcare education.']],
        ],
        'certifications' => [],
        'skills' => ['Human anatomy and physiology (basic)', 'Fundamentals of nursing & patient care', 'Vital signs monitoring & assessment', 'Basic first aid & wound care', 'Infection control & hygiene practices', 'Patient comfort & bedside assistance',
                     'Communication and interpersonal skills', 'Teamwork and collaboration', 'Time management and adaptability', 'Empathy and compassion', 'Willingness to learn clinical skills'],
        'languages' => [],
        'interests' => ['Patient care and nursing fundamentals; learning clinical healthcare procedures', 'Health and wellness awareness; yoga and physical fitness', 'Reading healthcare and medical articles; exploring community health topics', 'Participating in outdoor sports and cultural activities'],
        'activities' => ['Actively participating in nursing practical demonstrations, laboratory sessions, and classroom discussions.', 'Engaging in college healthcare awareness programs, seminars, and community health initiatives.', 'Demonstrating strong teamwork, empathy, and a willingness to learn during academic and practical training.'],
        'personal' => ['Father’s name' => 'Mr. Anoj Rakhal', 'Mother’s name' => 'Mrs. Tej Kumari Rakhal', 'Gender' => 'Female', 'Date of birth' => '14/02/2008', 'Course & batch' => 'GNM Nursing (1st Year)', 'Place' => 'Dehradun'],
    ],
    [
        'id' => 14, 'name' => 'Anmol Bharadwaj', 'photo' => 'anmol-bharadwaj.jpg', 'cv' => 'Anmol-Bharadwaj-CV.pdf',
        'program' => 'BPT', 'headline' => 'BPT Student · Physiotherapy',
        'phone' => '9541080024', 'email' => 'kabir824378@gmail.com', 'location' => 'Village Sadyali, Samba – 184121',
        'summary' => 'Motivated and compassionate Bachelor of Physiotherapy (BPT) student at Guru Nanak College, Dehradun, with a strong interest in rehabilitation and patient care. Aspires to become a proficient and compassionate physiotherapist, combining sound technical knowledge with clinical expertise. Eager to gain practical experience, enhance professional skills, and contribute to improving patients’ mobility, recovery and overall quality of life.',
        'education' => [
            ['Pursuing B.P.T. (Bachelor of Physiotherapy)', 'Guru Nanak College, Dehradun · H.N.B. Uttarakhand Medical Education University (HNBUMU)', 'Currently pursuing', ''],
            ['Class XII', 'Nalanda Academy, Kota Anantpura', '2026', '78%'],
            ['Class X', 'Nalanda Academy, Kota Anantpura', '2024', '70%'],
        ],
        'achievements' => [
            ['CBCAT Qualifier', ['Qualified the CBCAT examination, in which only 17% of the 147 candidates were selected.']],
            ['Clinical and Academic Experience — Guru Nanak College, Dehradun (BPT Programme)', ['Completed practical learning in college and gained knowledge of patient assessment and rehabilitation.', 'Participated in academic seminars and healthcare activities.', 'Demonstrated dedication, teamwork and a willingness to learn during clinical practice.']],
        ],
        'certifications' => [['Certificate in Cyber Crime', ''], ['Certificate in SCOA Data Entry Operator Training Program', '']],
        'skills' => ['Fundamental knowledge of human anatomy and physiology', 'Patient care and rehabilitation', 'Therapeutic exercises', 'Basic manual therapy techniques', 'Basic electrotherapy', 'Patient assessment and evaluation',
                     'Effective communication and interpersonal skills', 'Teamwork and collaboration', 'Problem-solving and critical thinking', 'Time management and adaptability', 'Empathy and compassion', 'Willingness to learn clinical skills'],
        'languages' => ['Hindi', 'English', 'German'],
        'interests' => ['Patient care and rehabilitation; learning new physiotherapy techniques', 'Health and fitness awareness; yoga and meditation', 'Reading medical and healthcare articles; research papers on health or sport', 'Playing outdoor sports'],
        'activities' => [],
        'personal' => ['Father’s name' => 'Mr. Ashay Kumar', 'Mother’s name' => 'Mrs. Saloni', 'Date of birth' => '16/12/2008', 'Gender' => 'Male', 'Nationality' => 'Indian', 'Place' => 'Samba'],
    ],
    [
        'id' => 15, 'name' => 'Arif Faizal', 'photo' => 'arif-faizal.jpg', 'cv' => 'Arif-Faizal-CV.pdf',
        'passport' => 'Arif-Faizal-Passport.pdf',
        'program' => 'BPT', 'headline' => 'BPT Student · Physiotherapy',
        'phone' => '8092911345', 'email' => 'faizalarif920@gmail.com', 'location' => 'Rehan Medical Hall, Kurihar Chowk, Kurihar Road, Raxaul, near Holly Care Hospital',
        'summary' => 'Motivated and compassionate Bachelor of Physiotherapy (BPT) student at Guru Nanak College, Dehradun, with a strong interest in rehabilitation and patient care. Aspires to become a proficient and compassionate physiotherapist, combining sound technical knowledge with clinical expertise. Eager to gain practical experience, enhance professional skills, and contribute to improving patients’ mobility, recovery and overall quality of life.',
        'education' => [
            ['B.P.T. (Bachelor of Physiotherapy)', 'Guru Nanak College, Dehradun · H.N.B. Uttarakhand Medical Education University (HNBUMU)', 'Currently pursuing', ''],
            ['Class XII (PCB)', 'Shri Ganesh Mahaveer +2 S.S School, Ramgarhwa, E.', '2024', ''],
            ['Class X', 'Shri Ganesh Mahaveer +2 S.S School, Ramgarhwa, E.', '2022', ''],
        ],
        'achievements' => [
            ['CBCAT Qualifier — Highly Competitive Selection', ['Qualified the CBCAT examination, in which only 17% of the 147 candidates who appeared were selected.', 'Demonstrated strong aptitude, preparation and performance under competitive conditions.']],
            ['Clinical and Academic Experience — Guru Nanak College, Dehradun (BPT Programme)', ['Completed practical learning in college and gained knowledge of patient assessment and rehabilitation.', 'Participated in academic seminars and healthcare activities.', 'Demonstrated dedication, teamwork and a willingness to learn during clinical practice.']],
        ],
        'certifications' => [['Certificate in Lab Technician', ''], ['Certificate in SCOA Data Entry Operator Training Program', '']],
        'skills' => ['Human anatomy and physiology (basic)', 'Patient care and rehabilitation', 'Therapeutic exercises', 'Basic manual therapy techniques', 'Basic electrotherapy', 'Patient assessment and evaluation',
                     'Communication and interpersonal skills', 'Teamwork and collaboration', 'Problem-solving and critical thinking', 'Time management and adaptability', 'Empathy and compassion', 'Willingness to learn clinical skills'],
        'languages' => [],
        'interests' => ['Patient care and rehabilitation; learning new physiotherapy techniques', 'Health and fitness awareness; yoga and meditation', 'Reading medical and healthcare articles; research papers on health or sport', 'Playing outdoor sports'],
        'activities' => [],
        'personal' => ['Father’s name' => 'Md. Jafil', 'Mother’s name' => 'Fatima Khatoon', 'Gender' => 'Male', 'Date of birth' => '01/07/2004', 'Nationality' => 'Indian', 'Place' => 'Raxaul'],
    ],
    [
        'id' => 16, 'name' => 'Arpita Kashyap', 'photo' => 'arpita-kashyap.jpg', 'cv' => 'Arpita-Kashyap-CV.pdf',
        'passport' => 'Arpita-Kashyap-Passport.pdf',
        'program' => 'BSc Nursing', 'headline' => 'B.Sc. Nursing Student',
        'phone' => '8679765587', 'email' => 'arpita0421kashyap@gmail.com', 'location' => 'Bareilly, Uttar Pradesh',
        'linkedin' => 'https://linkedin.com/in/arpita-kashyap-60354a438',
        'summary' => 'A compassionate, dedicated and enthusiastic B.Sc. Nursing student at Guru Nanak College, Dehradun, with a strong passion for patient care and healthcare service. Seeking an opportunity to utilize my clinical knowledge, communication skills and caring attitude in a professional healthcare setting. I aspire to provide safe, quality and patient-centered care while continuously enhancing my clinical expertise and contributing positively to the healthcare team.',
        'education' => [
            ['Pursuing B.Sc. Nursing', 'Guru Nanak College, Dehradun', 'Currently pursuing', ''],
            ['Senior Secondary (12th PCB)', 'Open Board of Schooling, Assam', '2026', '78.8%'],
            ['Secondary School (10th)', 'Bishop Conrad Senior Secondary School, Dohna, Bareilly, Uttar Pradesh', '2023', '54.5%'],
        ],
        'achievements' => [
            ['CBCAT Qualifier', ['Qualified the CBCAT examination, in which only 17% of the 147 candidates were selected.', 'Demonstrated strong aptitude and preparation under competitive conditions.']],
        ],
        'certifications' => [],
        'skills' => ['Patient-Centered Care & Compassionate Nursing', 'Basic Clinical & Nursing Skills', 'Vital Signs Monitoring & Patient Assessment', 'Medication Administration & Safety Awareness', 'Infection Prevention and Control', 'Effective Communication & Interpersonal Skills'],
        'languages' => [],
        'interests' => ['Gaming & Digital Entertainment', 'Creative Editing & Digital Content Creation', 'Creative Writing & Content Development', 'Healthcare, Patient Care & Nursing Practice', 'Learning, Personal & Professional Development', 'Communication & Public Speaking', 'Creative Thinking & Problem-Solving'],
        'activities' => [],
        'personal' => [],
    ],
    [
        'id' => 17, 'name' => 'Arshdeep Singh', 'photo' => 'arshdeep-singh.jpg', 'cv' => 'Arshdeep-Singh-CV.pdf',
        'passport' => 'Arshdeep-Singh-Passport.pdf',
        'program' => 'BPT', 'headline' => 'BPT Student · Physiotherapy',
        'phone' => '94175-01694 · 79869-58912', 'email' => 'arshdeep21102006@gmail.com', 'location' => 'Barnala, Punjab, India',
        'linkedin' => 'https://linkedin.com/in/arshdeep-singh-671a84440',
        'summary' => 'A motivated and dedicated Bachelor of Physiotherapy student with a strong interest in healthcare, physiotherapy, patient care and professional development. Interested in developing clinical knowledge, practical skills, communication abilities and gaining international exposure while contributing positively to the healthcare field.',
        'education' => [
            ['Bachelor of Physiotherapy (BPT)', 'Guru Nanak College, Dehradun', '2026 – Present', ''],
            ['Senior Secondary (Class XII)', 'GPS Kattu, Barnala, Punjab · PSEB · Medical 85%, Non-Medical 82%', '', '85%'],
            ['Secondary (Class X)', 'Baba Gandha Singh Public School, Barnala, Punjab · CBSE', '', '82%'],
        ],
        'achievements' => [
            ['CBCAT Examination — Qualified', ['Qualified the CBCAT examination, in which only 17% of the 147 candidates were selected.']],
        ],
        'certifications' => [
            ['AI Applications in Healthcare', 'Simplilearn SkillUp — foundational knowledge of artificial intelligence and its applications in the healthcare sector'],
            ['Cybersecurity in Healthcare', 'Simplilearn SkillUp — foundational awareness of cybersecurity concepts and their importance in protecting healthcare information'],
            ['Introduction to Artificial Intelligence', 'Simplilearn SkillUp — foundational knowledge of AI concepts and emerging technologies'],
            ['Introduction to Cloud Security', 'Simplilearn SkillUp — foundational knowledge of cloud security'],
        ],
        'skills' => ['Communication and interpersonal skills', 'Teamwork and cooperation', 'Presentation and public speaking', 'Basic computer skills', 'Time management', 'Adaptability and willingness to learn', 'Basic understanding of anatomy and physiology', 'Patient care oriented approach'],
        'languages' => ['Punjabi (native / fluent)', 'Hindi (fluent)', 'English (working proficiency)', 'German (beginner, A1)'],
        'interests' => ['Physiotherapy and healthcare', 'Human anatomy and physiology', 'Patient care and rehabilitation', 'German language and international healthcare', 'Fitness, exercise and healthy living'],
        'activities' => [],
        'personal' => [],
    ],
    [
        'id' => 1, 'name' => 'Bhakti', 'photo' => 'bhakti.jpg', 'cv' => 'Bhakti-CV.pdf',
        'passport' => 'Bhakti-Passport.pdf',
        'program' => 'BPT', 'headline' => 'Bachelor of Physiotherapy Student',
        'phone' => '+91 79881 74991', 'email' => '', 'location' => 'Dehradun, Uttarakhand',
        'summary' => 'Motivated Bachelor of Physiotherapy (BPT) student with experience in athletics, competitive sports and student leadership. Interested in healthcare, sports rehabilitation and continuous professional development. Brings a disciplined, collaborative approach and a strong willingness to learn.',
        'education' => [
            ['Bachelor of Physiotherapy (BPT), 1st Semester', 'Guru Nanak College, Dehradun', 'Currently pursuing', ''],
            ['Senior Secondary (Class XII) — PCB', 'Sanjay Gandhi Memorial Public Sr. Sec. School, Ladwa, Haryana', '2025 – 2026', ''],
            ['Secondary (Class X)', 'Sanjay Gandhi Memorial Public Sr. Sec. School, Ladwa, Haryana', '2023 – 2024', ''],
        ],
        'achievements' => [
            ['CBCAT — Qualified', ['Selection rate: 17% · Candidates: 147']],
            ['Sports Achievements', ['National-level participation with a Gold Medal.', 'State-level sports participation and achievements.', 'Athletics participation, including the 800-metre race.', 'Recipient of multiple sports and achievement certificates.']],
            ['School Captain', ['Demonstrated responsibility and supported coordination of student activities.']],
            ['Sports Captain', ['Contributed to sports activities and promoted teamwork, discipline and sportsmanship.']],
        ],
        'certifications' => [
            ['Cybersecurity in Healthcare', '7 December 2026 · Certificate Code: 11129559'],
            ['Introduction to Artificial Intelligence', '5 December 2026 · Certificate Code: 11123568'],
            ['Sports & extracurricular certificates', 'Additional sports and extracurricular achievement certificates'],
        ],
        'skills' => ['Leadership & Teamwork', 'Communication', 'Time Management', 'Discipline', 'Sportsmanship', 'Team Coordination'],
        'languages' => ['English', 'Hindi', 'Punjabi'],
        'interests' => [],
        'activities' => ['Participation in school and college events, cultural activities, writing competitions and other extracurricular programmes.'],
        'personal' => [],
    ],
    [
        'id' => 18, 'name' => 'Gurnoor Singh', 'photo' => 'gurnoor-singh.jpg', 'cv' => 'Gurnoor-Singh-CV.pdf',
        'passport' => 'Gurnoor-Singh-Passport.pdf',
        'program' => 'BPT', 'headline' => 'BPT Student · Physiotherapy',
        'phone' => '7009802047', 'email' => 'urguru31@gmail.com', 'location' => 'Dehradun, Uttarakhand, India',
        'linkedin' => 'https://linkedin.com/in/gurnoor-singh-boparai-53358a440',
        'summary' => 'Motivated and dedicated Bachelor of Physiotherapy student at Guru Nanak College, Dehradun, with a strong interest in healthcare, physiotherapy and patient care. Keen to develop clinical knowledge, practical skills and communication abilities while contributing positively to the healthcare field.',
        'focus' => 'To gain practical exposure, strengthen professional skills and continue learning in the areas of rehabilitation, patient care and physiotherapy.',
        'education' => [
            ['Bachelor of Physiotherapy (BPT)', 'Guru Nanak College, Dehradun', '2026 – Present', ''],
            ['Senior Secondary (Class XII)', '', '', '93.2%'],
            ['Secondary (Class X)', '', '', '96.2%'],
        ],
        'achievements' => [
            ['CBCAT Examination — Qualified', ['Qualified the CBCAT examination, in which only 17% of the 147 candidates were selected.']],
        ],
        'certifications' => [
            ['AI Applications in Healthcare', 'Simplilearn SkillUp — completed a course introducing artificial intelligence and its applications in the healthcare sector'],
            ['Cybersecurity in Healthcare', 'Simplilearn SkillUp — developed foundational awareness of cybersecurity concepts and the importance of protecting healthcare information'],
            ['Introduction to Artificial Intelligence', 'Simplilearn SkillUp — built foundational knowledge of AI concepts and emerging technologies'],
        ],
        'skills' => ['Communication and interpersonal skills', 'Public speaking and presentation', 'Teamwork and cooperation', 'Adaptability and willingness to learn', 'Time management', 'Basic computer skills', 'Patient-centred approach', 'Basic anatomy and physiology'],
        'languages' => ['Punjabi (fluent)', 'Hindi (fluent)', 'English (fluent)', 'German (beginner)'],
        'interests' => ['Physiotherapy, healthcare and patient-centred rehabilitation', 'Music, public speaking and personal development', 'Learning new skills and German language', 'Healthy living and patient care'],
        'activities' => [],
        'personal' => ['Date of birth' => '31 December 2008', 'Nationality' => 'Indian', 'Father’s name' => 'Ramandeep Singh', 'Mother’s name' => 'Rupinder Kaur', 'Place' => 'Dehradun'],
    ],
    [
        'id' => 19, 'name' => 'Harkanwal Kaur', 'photo' => 'harkanwal-kaur.jpg', 'cv' => 'Harkanwal-Kaur-CV.pdf',
        'program' => 'BPT', 'headline' => 'BPT Student · Physiotherapy',
        'phone' => '', 'email' => 'harkanwalkaur547@gmail.com', 'location' => 'Nabha, Punjab',
        'summary' => 'Motivated and compassionate Bachelor of Physiotherapy (BPT) student at Guru Nanak College, Dehradun, with a strong interest in rehabilitation and patient care. Eager to develop skills, gain practical experience and contribute to improving mobility, recovery and overall quality of life.',
        'education' => [
            ['Bachelor of Physiotherapy (BPT)', 'Guru Nanak College (GNC), Dehradun · B-Fit College, Sudhowala, Dehradun', 'Pursuing', ''],
            ['Senior Secondary (12th)', 'Govt. Girls Senior Secondary School, Nabha, Punjab', '2024', '90%'],
            ['Secondary (10th)', 'Govt. Girls Senior Secondary School, Nabha, Punjab', '2022', '92%'],
        ],
        'achievements' => [
            ['CBCAT Qualifier', ['Qualified the CBCAT examination, in which only 17% of the 147 candidates were selected.']],
            ['Clinical and academic experience', ['Completed practical training in college and gained knowledge of patient assessment and rehabilitation.', 'Participated in academic seminars and healthcare activities.', 'Demonstrated dedication, teamwork and a willingness to learn during clinical practice.']],
        ],
        'certifications' => [
            ['Certificate in Cyber Crime', 'Simplilearn SkillUp — completed a course on cyber crime, building foundational awareness of common online threats and safe digital practices'],
            ['Certificate in SCOA Data Entry Operator Training Program', ''],
        ],
        'skills' => ['Patient care and rehabilitation', 'Communication and teamwork', 'Basic knowledge of anatomy', 'Problem solving', 'Sports and fitness'],
        'languages' => ['Hindi', 'English', 'German'],
        'interests' => ['Patient care and rehabilitation; learning new physiotherapy techniques', 'Health and fitness awareness; yoga and meditation', 'Reading medical and healthcare journals, travelling, sports and exploring new places', 'Painting, listening to music'],
        'activities' => [],
        'personal' => ['Father’s name' => 'Gurvinder Singh', 'Mother’s name' => 'Manmeet Kaur', 'Gender' => 'Female', 'Date of birth' => '05/04/2007', 'Nationality' => 'Indian'],
    ],
    [
        'id' => 10, 'name' => 'Jasmeet Kaur', 'photo' => 'jasmeet-kaur.jpg', 'cv' => 'Jasmeet-Kaur-CV.pdf',
        'passport' => 'Jasmeet-Kaur-Passport.pdf',
        'program' => 'GNM', 'headline' => 'Nursing · GNM Student',
        'phone' => '7291926008', 'email' => 'jass.jia414@gmail.com', 'location' => 'WZ 48, Gali No. 8, Krishna Park, New Delhi',
        'summary' => 'To build a successful career as a dedicated and skilled Nurse, using my knowledge and compassion to provide quality patient care, support healthcare professionals, and contribute positively to the medical field. I aim to continue learning, grow in my profession, and make a meaningful difference in the lives of patients and society.',
        'education' => [
            ['GNM', 'Guru Nanak College of Pharmaceutical & Paramedical Sciences · H.N.B. Uttarakhand Medical Education University', '2029 · Currently pursuing', ''],
            ['Class XII', 'Maharaja Pratap Inter College, Uttarakhand Board', '2026', '63.2%'],
            ['Class X', 'Guru Harkrishan Public School, CBSE, New Delhi', '2024', '56.6%'],
        ],
        'achievements' => [
            ['CBCAT Qualifier — Highly competitive selection', ['Qualified the CBCAT examination, in which only 17% of the 147 candidates were selected.', 'Demonstrated strong aptitude and preparation under competitive conditions.']],
            ['Key skills in practice', [
                'Patient Care & Clinical Support — compassionate and dedicated towards patient care, with strong communication skills and the ability to work in a healthcare environment.',
                'Nursing Procedures — knowledge of basic nursing procedures, patient monitoring, infection control and first aid.',
                'Teamwork & Empathy — works effectively with the healthcare team and provides emotional support to patients and their families.',
                'Attention to Detail — careful in following medical protocols and maintaining records.',
                'Learning Agility — eager to learn new medical techniques and improve professional skills.',
            ]],
        ],
        'certifications' => [],
        'skills' => ['Patient Care & Clinical Support', 'Nursing Procedures', 'Teamwork & Empathy', 'Attention to Detail', 'Learning Agility'],
        'languages' => [],
        'interests' => ['Listening to Music', 'Travelling & Exploring New Places', 'Dance'],
        'activities' => [],
        'personal' => [],
    ],
    [
        'id' => 2, 'name' => 'Kashish', 'photo' => 'kashish.jpg', 'cv' => 'Kashish-CV.pdf',
        'program' => 'BPT', 'headline' => 'BPT Student · Physiotherapy',
        'phone' => '8935980039', 'email' => 'sharmakashis332@gmail.com', 'location' => '1027 Pondha Village, Dehradun, Uttarakhand – 248007',
        'summary' => 'Motivated and compassionate Bachelor of Physiotherapy (BPT) student at Guru Nanak College, Dehradun, with a strong interest in rehabilitation and patient care. Aspires to become a proficient and compassionate physiotherapist, combining sound technical knowledge with clinical expertise. Eager to gain practical experience, enhance professional skills, and contribute to improving patients’ mobility, recovery and overall quality of life.',
        'education' => [
            ['B.P.T. (Bachelor of Physiotherapy)', 'Guru Nanak College, Dehradun · H.N.B. Uttarakhand Medical Education University (HNBUMU)', 'Currently pursuing', ''],
            ['Class XII', 'Sarvodaya Vidyalaya, CBSE Board', '2026', '80%'],
            ['Class X', 'Sarvodaya Vidyalaya, CBSE Board', '2024', '76%'],
        ],
        'achievements' => [
            ['CBCAT Qualifier — Highly Competitive Selection', ['Qualified the CBCAT examination, in which only 17% of the 147 candidates who appeared were selected.', 'Demonstrated strong aptitude, preparation and performance under competitive conditions.']],
            ['Clinical and Academic Experience — Guru Nanak College, Dehradun (BPT Programme)', ['Completed practical learning in college and gained knowledge of patient assessment and rehabilitation.', 'Participated in academic seminars and healthcare activities.', 'Demonstrated dedication, teamwork and a willingness to learn during clinical practice.']],
        ],
        'certifications' => [['Certificate in Cyber Crime', ''], ['Certificate in SCOA Data Entry Operator Training Program', '']],
        'skills' => ['Human anatomy and physiology (basic)', 'Patient care and rehabilitation', 'Therapeutic exercises', 'Basic manual therapy techniques', 'Basic electrotherapy', 'Patient assessment and evaluation',
                     'Communication and interpersonal skills', 'Teamwork and collaboration', 'Problem-solving and critical thinking', 'Time management and adaptability', 'Empathy and compassion', 'Willingness to learn clinical skills'],
        'languages' => [],
        'interests' => ['Patient care and rehabilitation; learning new physiotherapy techniques', 'Health and fitness awareness; yoga and meditation', 'Reading medical and healthcare articles; research papers on health or sport', 'Playing outdoor sports'],
        'activities' => [],
        'personal' => ['Father’s name' => 'Mr. Anjani Kumar Sharma', 'Mother’s name' => 'Mrs. Guddi Devi', 'Gender' => 'Female', 'Date of birth' => '15/04/2006', 'Nationality' => 'Indian', 'Place' => 'Dehradun'],
    ],
    [
        'id' => 20, 'name' => 'Khwaeesh Bhola', 'photo' => 'khwaeesh-bhola.jpg', 'cv' => 'Khwaeesh-Bhola-CV.pdf',
        'passport' => 'KHWAEESH-Pasport.pdf',
        'program' => 'BPT', 'headline' => 'BPT Student · Global Batch',
        'phone' => '9354926393', 'email' => 'khwaeesh16@gmail.com', 'location' => 'RP Block-102, Pitampura, New Delhi',
        'summary' => 'To establish myself as a proficient and compassionate Physiotherapist, combining strong anatomical knowledge, clinical skills and a patient-centered approach to deliver effective rehabilitation and high-quality physiotherapy care. I aspire to continuously learn and adapt to evidence-based techniques and emerging therapeutic practices, uphold the highest standards of patient safety and professional ethics, and contribute meaningfully to patient recovery and the growth of the healthcare organization. Through English (IELTS) and German language training in the Global Batch, I am also preparing to work confidently in international healthcare settings.',
        'education' => [
            ['B.P.T.', 'Guru Nanak College, Dehradun · H.N.B. Uttarakhand Medical Education University', '2026 · Pursuing', ''],
            ['Class XII', 'M.M. Public School, Vasudha Enclave', '2025', '70%'],
            ['Class X', 'M.M. Public School, Vasudha Enclave', '2023', '75%'],
        ],
        'achievements' => [
            ['CBCAT Qualifier', ['Qualified the CBCAT examination, in which only 17% of the 147 candidates were selected.', 'Demonstrated strong aptitude and preparation under competitive conditions.']],
            ['Indian Art Contest', ['Participated in the Indian Art Contest.']],
            ['Key skills in practice', [
                'Anatomical Knowledge — sound understanding of human anatomy, bony landmarks and body planes relevant to physiotherapy practice.',
                'Biomechanics & Movement Analysis — basic proficiency in joint movements, posture and body mechanics for safe exercise and mobility techniques.',
                'Exercise Therapy Fundamentals — foundational knowledge of therapeutic exercise principles, range of motion and basic patient positioning, from first-year coursework.',
                'Patient Handling & Safety — awareness of safe positioning, comfort and body mechanics, with hygiene and infection control practices.',
                'Patient Empathy & Reassurance — understands patient concerns, provides encouragement and maintains dignity and comfort.',
                'Clear Verbal Instructions — gives clear, simple instructions on movement, posture, breathing and exercise for safe, correct performance.',
                'Cultural Awareness & Adaptability — respect for cultural diversity and adaptability through Global Batch exposure.',
                'Attention to Detail — carefully checks patient information, positioning and instructions to minimise errors.',
                'Interdisciplinary Collaboration — works respectfully with peers, faculty and healthcare professionals to support coordinated patient care.',
            ]],
        ],
        'certifications' => [['AI Applications in Healthcare', ''], ['Introduction to Artificial Intelligence', ''], ['Graph Machine Learning', ''], ['Cybersecurity and Data', '']],
        'skills' => ['Anatomical Knowledge', 'Biomechanics & Movement Analysis', 'Exercise Therapy Fundamentals', 'Patient Handling & Safety', 'Patient Empathy & Reassurance', 'Clear Verbal Instructions',
                     'Cultural Awareness & Adaptability', 'Attention to Detail', 'Interdisciplinary Collaboration'],
        'languages' => ['English (IELTS preparation)', 'German (working towards A1)'],
        'interests' => ['Cooking', 'Traveling'],
        'activities' => [],
        'personal' => ['Father’s name' => 'Vishal Bhola', 'Mother’s name' => 'Renu Bhola', 'Gender' => 'Female', 'Date of birth' => '12 April 2007', 'Nationality' => 'Indian'],
    ],
    [
        'id' => 3, 'name' => 'Mayuri', 'photo' => 'mayuri.jpg', 'cv' => 'Mayuri-CV.pdf',
        'passport' => 'Mayuri-Passport.pdf',
        'program' => 'BPT', 'headline' => 'BPT Student · Global Batch',
        'phone' => '6283545015', 'email' => 'mayuriswaroop62007@gmail.com', 'location' => 'Pathankot, Punjab',
        'summary' => 'Ambitious and future-focused Bachelor of Physiotherapy (BPT) student enrolled in the Global Batch, with a keen interest in integrating advanced physiotherapy practices with emerging healthcare technologies. Aspiring to develop expertise in AI-driven rehabilitation, robotics-assisted therapy, machine learning applications, and technology-enabled patient care, while gaining strong clinical and practical competencies. Eager to contribute to the evolving global healthcare landscape through evidence-based rehabilitation, innovation, interdisciplinary collaboration, and a patient-centred approach, with the long-term vision of becoming a technologically proficient physiotherapy professional.',
        'education' => [
            ['BPT (Global Batch)', 'Guru Nanak College, Dehradun — focus on advanced physiotherapy, patient care, AI, Robotics, Machine Learning and technology-driven rehabilitation', '2026 – Pursuing', ''],
            ['Senior Secondary (12th), PCB', 'J.M.K. International School, Pathankot, Punjab', '2025', '70%'],
            ['Secondary School (10th)', 'Jawahar Navodaya Vidyalaya, Pathankot, Punjab', '2023', '70%'],
        ],
        'achievements' => [['CBCAT — Qualified', ['Selection rate: 17% · Candidates: 147']]],
        'certifications' => [
            ['AI Applications in Healthcare', 'Simplilearn SkillUp — online certification course giving foundational knowledge of artificial intelligence and its emerging applications in healthcare'],
            ['Calligraphy Certification', '2021 — school-level certification demonstrating creativity, attention to detail and artistic proficiency'],
        ],
        'skills' => ['AI in Healthcare & Digital Health Technologies', 'Machine Learning Applications in Healthcare', 'Technology-Enabled Patient Assessment & Monitoring', 'German Language & Cross-Cultural Communication',
                     'Teamwork, Leadership & Interdisciplinary Collaboration', 'Public Speaking & Professional Communication', 'Problem-Solving, Critical Thinking & Adaptability', 'Continuous Learning & Professional Development'],
        'languages' => [],
        'interests' => ['AI-Enabled Medical Technologies', 'Healthcare Research & Emerging Technologies', 'Physiotherapy & Rehabilitation', 'Public Speaking & Professional Communication', 'Calligraphy & Creative Arts'],
        'activities' => ['Sports & Cultural Meet (2019 – 2020) — participated with teamwork, discipline and enthusiasm for extracurricular activities.'],
        'personal' => [],
    ],
    [
        'id' => 4, 'name' => 'Palakdeep Kaur Randhawa', 'photo' => 'palakdeep-kaur.jpg', 'cv' => 'Palakdeep-Kaur-Randhawa-CV.pdf',
        'passport' => 'Palakdeep-Kaur-Passport.pdf',
        'program' => 'BPT', 'headline' => 'B.P.T. Student · Global Batch',
        'phone' => '7906601079', 'email' => 'palakrandhawa326@gmail.com', 'location' => 'Bazpur (U.S. Nagar), Uttarakhand, India',
        'summary' => 'To establish myself as a proficient and compassionate Physiotherapist, combining strong anatomical knowledge, clinical skills, and a patient-centred approach to deliver effective rehabilitation and high-quality physiotherapy care. I aspire to continuously learn and adapt to evidence-based techniques, uphold the highest standards of patient safety and professional ethics, and contribute to patient recovery and the growth of the healthcare organisation. Through English (IELTS) and German training in the Global Batch, I am preparing to work in international healthcare settings.',
        'education' => [
            ['B.P.T.', 'Guru Nanak College, Dehradun · H.N.B. Uttarakhand Medical Education University', '2026 – Pursuing', ''],
            ['Class XII', 'Sri Dasmesh School, Bazpur', '2019', '72.8%'],
            ['Class X', 'Sri Dasmesh School, Bazpur', '2017', '78.2%'],
        ],
        'achievements' => [['CBCAT — Qualified', ['Selection rate: 17% · Candidates: 147']]],
        'certifications' => [['AI Applications in Healthcare', ''], ['Introduction to Artificial Intelligence', ''], ['Graph Machine Learning', ''], ['Cybersecurity and Data', ''], ['Indian Art Contest', '']],
        'skills' => ['Anatomical Knowledge', 'Biomechanics & Movement Analysis', 'Exercise Therapy Fundamentals', 'Patient Handling & Safety', 'Patient Empathy & Reassurance', 'Clear Verbal Instructions',
                     'Cultural Awareness & Adaptability', 'Attention to Detail', 'Interdisciplinary Collaboration'],
        'languages' => ['English (preparing for IELTS)', 'German (learning, working towards A1)'],
        'interests' => [],
        'activities' => ['Hobbies: crochet and creative DIYs'],
        'personal' => [],
    ],
    [
        'id' => 24, 'name' => 'Pari Sharma', 'photo' => 'pari-sharma.jpg', 'cv' => 'Pari-Sharma-CV.pdf',
        'program' => 'BPT', 'headline' => 'BPT Student · Physiotherapy',
        'phone' => '8199987456', 'email' => 'parisharma10122008@gmail.com', 'location' => 'Dhanora Jattan Village, Kurukshetra, Haryana – 136132',
        'summary' => 'Motivated and compassionate Bachelor of Physiotherapy (BPT) student at Guru Nanak College, Dehradun, with a strong interest in rehabilitation and patient care. Aspires to become a proficient and compassionate physiotherapist, combining sound technical knowledge with clinical expertise. Eager to gain practical experience, enhance professional skills, and contribute to improving patients’ mobility, recovery and overall quality of life.',
        'education' => [
            ['B.P.T. (Bachelor of Physiotherapy)', 'Guru Nanak College, Dehradun · H.N.B. Uttarakhand Medical Education University (HNBUMU)', 'Currently pursuing', ''],
            ['Class XII', 'Sanjaya Gandhi Memorial Public School, Ladwa', '2026', '78%'],
            ['Class X', 'Sanjaya Gandhi Memorial Public School, Ladwa', '2024', '70%'],
        ],
        'achievements' => [
            ['CBCAT Qualifier — Highly Competitive Selection', ['Qualified the CBCAT examination, in which only 17% of the 147 candidates who appeared were selected.', 'Demonstrated strong aptitude, preparation and performance under competitive conditions.']],
            ['Clinical and Academic Experience — Guru Nanak College, Dehradun (BPT Programme)', ['Completed practical learning in college and gained knowledge of patient assessment and rehabilitation.', 'Participated in academic seminars and healthcare activities.', 'Demonstrated dedication, teamwork and a willingness to learn during clinical practice.']],
        ],
        'certifications' => [['Certificate in Cyber Crime', ''], ['Certificate in SCOA Data Entry Operator Training Program', '']],
        'skills' => ['Human anatomy and physiology (basic)', 'Patient care and rehabilitation', 'Therapeutic exercises', 'Basic manual therapy techniques', 'Basic electrotherapy', 'Patient assessment and evaluation',
                     'Communication and interpersonal skills', 'Teamwork and collaboration', 'Problem-solving and critical thinking', 'Time management and adaptability', 'Empathy and compassion', 'Willingness to learn clinical skills'],
        'languages' => ['Hindi', 'English', 'German'],
        'interests' => ['Patient care and rehabilitation; learning new physiotherapy techniques', 'Health and fitness awareness; yoga and meditation', 'Reading medical and healthcare articles; research papers on health or sport', 'Playing outdoor sports'],
        'activities' => [],
        'personal' => ['Father’s name' => 'Mr. Jitender Sharma', 'Mother’s name' => 'Mrs. Savita Devi', 'Gender' => 'Female', 'Date of birth' => '10/12/2008', 'Nationality' => 'Indian', 'Place' => 'Kurukshetra'],
    ],
    [
        'id' => 11, 'name' => 'Preet Chauhan', 'photo' => 'preet-chauhan.jpg', 'cv' => 'Preet-Chauhan-CV.pdf',
        'program' => 'BPT', 'headline' => 'Aspiring Physiotherapist · B.P.T. (Pursuing)',
        'phone' => '9311246421', 'email' => '', 'location' => 'Dehradun, Uttarakhand',
        'summary' => 'To become a proficient and compassionate professional Physiotherapist, combining strong technical knowledge, clinical expertise and a patient-centred approach to deliver safe, effective and high-quality rehabilitation services. Aspires to continuously learn and adapt to emerging physiotherapy techniques and healthcare technologies, uphold the highest standards of patient safety and professional ethics, and contribute meaningfully to patient care and the growth of the healthcare organisation.',
        'education' => [
            ['B.P.T. (Bachelor of Physiotherapy)', '', 'Currently pursuing', ''],
            ['XII (Senior Secondary)', 'National Institute of Open Schooling', 'Completed', '78%'],
            ['X (Secondary)', 'Sh. S. N. Sidheshwar Sr. Sec. Public School, Sector-9, HUDA Market, Gurugram, Haryana', 'Completed', '77%'],
        ],
        'achievements' => [
            ['CBCAT Qualifier — Highly competitive selection', ['Qualified the CBCAT examination, in which only 17% of the 147 candidates were selected.', 'Demonstrated strong aptitude and preparation under competitive conditions.']],
            ['Core competencies', [
                'Therapeutic Exercise & Mobilisation — basic proficiency in therapeutic exercises, joint mobilisation and rehabilitation techniques with correct patient handling.',
                'Patient Safety & Hygiene — follows infection-control practices and uses equipment carefully to minimise risk to patients and staff.',
                'Empathy & Communication — reassures patients, maintains dignity and gives clear, simple instructions on exercises, positioning and breathing.',
                'Teamwork & Detail — works professionally with doctors, nurses and physiotherapists; checks posture, technique and patient information carefully.',
            ]],
        ],
        'certifications' => [['AI for Healthcare Clinical Insights', 'Simplilearn SkillUP · 8 October 2026 · Certificate code: 10844834 — successfully completed this free online course, demonstrating initiative and a commitment to deepening skills in the healthcare field']],
        'skills' => ['Therapeutic exercise and mobilisation', 'Anatomical positioning', 'Patient safety and hygiene', 'Patient empathy and reassurance', 'Clear verbal instructions', 'Attention to detail', 'Interdisciplinary collaboration'],
        'languages' => ['Hindi', 'English', 'German'],
        'interests' => [],
        'activities' => ['Hobbies: listening to music', 'Travelling and exploring new places', 'Cooking and trying new recipes'],
        'personal' => ['Father’s name' => 'Mr. Tek Chand Singh', 'Mother’s name' => 'Mrs. Sunita', 'Gender' => 'Male', 'Date of birth' => '24/07/2004', 'Nationality' => 'Indian', 'Place' => 'Dehradun'],
    ],
    [
        'id' => 5, 'name' => 'Pushkar Saini', 'photo' => 'pushkar-saini.jpg', 'cv' => 'Pushkar-Saini-CV.pdf',
        'passport' => 'Pushkar-Saini-Passport.pdf',
        'program' => 'BPT', 'headline' => 'Aspiring Physiotherapist · B.P.T. (Pursuing)',
        'phone' => '8595707040', 'email' => '', 'location' => '',
        'summary' => 'To become a proficient and compassionate professional Physiotherapist, combining strong technical knowledge, clinical expertise and a patient-centred approach to deliver safe, effective and high-quality rehabilitation services. I aspire to continuously learn and adapt to emerging physiotherapy techniques and healthcare technologies, uphold the highest standards of patient safety and professional ethics, and make a meaningful contribution to patient care and the growth of the healthcare organisation.',
        'education' => [
            ['B.P.T. (Bachelor of Physiotherapy)', '', 'Currently pursuing', ''],
            ['XII (Senior Secondary)', 'Delhi Scholars International School, Faridabad', '', '77%'],
            ['X (Secondary)', 'Grand Columbus International School, Faridabad', '', '76%'],
        ],
        'achievements' => [['CBCAT — Qualified', ['Selection rate: 17% · Candidates: 147']]],
        'certifications' => [['AI Applications in Healthcare', 'Simplilearn SkillUP online course · 8 October 2026 · Certificate code: 10858856']],
        'skills' => ['Therapeutic Exercise & Mobilisation', 'Anatomical Positioning', 'Patient Safety & Hygiene', 'Patient Empathy & Reassurance', 'Clear Verbal Instructions', 'Attention to Detail', 'Interdisciplinary Collaboration'],
        'languages' => ['Hindi', 'English', 'German'],
        'interests' => [],
        'activities' => ['Hobbies: listening to music', 'Travelling and exploring new places', 'Cooking and trying new recipes'],
        'personal' => [],
    ],
    [
        'id' => 21, 'name' => 'Rajni Kumari', 'photo' => 'rajni-kumari.jpg', 'cv' => 'Rajni-Kumari-CV.pdf',
        'passport' => 'Rajni-Kumari-Passport.pdf',
        'program' => 'BPT', 'headline' => 'BPT (Global) Student · Aspiring Physiotherapist',
        'phone' => '9233019075', 'email' => 'rajnikumarimanipur@gmail.com', 'location' => 'Manipur',
        'summary' => 'Aspiring physiotherapist currently pursuing BPT, with a long-term goal of becoming a skilled, evidence-based clinician specializing in musculoskeletal and sports rehabilitation. I aim to build strong clinical expertise through internships, workshops and further certifications, and later pursue an MPT to deepen my specialization. My vision is to help patients recover mobility, reduce pain and regain independence, while growing into a compassionate and ethical healthcare professional.',
        'education' => [
            ['B.P.T. (Global)', 'Guru Nanak College, Dehradun · H.N.B. Uttarakhand Medical Education University', '2026 · Pursuing', ''],
        ],
        'achievements' => [
            ['CBCAT Qualifier — Highly competitive selection', ['Qualified the CBCAT examination, in which only 17% of the 147 candidates were selected.', 'Demonstrated strong aptitude and preparation under competitive conditions.']],
            ['Key skills in practice', [
                'Foundational Anatomy and Physiology Knowledge — strong foundation in human anatomy, physiology and biomechanics as part of BPT coursework.',
                'Basic Physiotherapy Assessment Awareness — familiar with basic assessment concepts including ROM, posture and vital signs.',
                'Introductory Exercise Therapy Concepts — learning fundamentals of exercise therapy through practical lab sessions.',
                'Communication and Empathy — good communication skills with a caring, respectful attitude towards patients and peers.',
                'Learning Ability and Academic Discipline — quick learner, dedicated to building strong clinical fundamentals.',
            ]],
        ],
        'certifications' => [['Introduction to Artificial Intelligence', ''], ['Ethical Generative AI in Software Engineering', '']],
        'skills' => ['Anatomy and Physiology', 'Physiotherapy Assessment Awareness', 'Exercise Therapy Concepts', 'Communication and Empathy', 'Learning Ability and Academic Discipline'],
        'languages' => [],
        'interests' => ['Listening to music', 'Travelling and exploring new places', 'Cooking and trying new recipes'],
        'activities' => [],
        'personal' => ['Father’s name' => 'Amiri Shah', 'Mother’s name' => 'Sudha Devi', 'Gender' => 'Female', 'Date of birth' => '19-07-2008', 'Nationality' => 'Indian'],
    ],
    [
        'id' => 22, 'name' => 'Sneha Kumari', 'photo' => 'sneha-kumari.jpg', 'cv' => 'Sneha-Kumari-CV.pdf',
        'passport' => 'Sneha-Kumari-Passport.pdf',
        'program' => 'GNM', 'headline' => 'GNM Nursing Student',
        'phone' => '+91 95470 63777', 'email' => 'snehakumari0478@gmail.com', 'location' => 'Kela Bagan Dilawarganj, Kishanganj, Bihar – 855107',
        'summary' => 'Motivated and compassionate General Nursing and Midwifery (GNM) student at Guru Nanak College, Dehradun, with a strong interest in patient care and nursing practice. Aspires to become a proficient and compassionate nursing professional, combining sound technical knowledge with clinical expertise. Eager to gain practical experience, enhance professional skills and contribute to improving patients’ recovery and overall quality of life.',
        'education' => [
            ['B.M.R.I.T', 'Guru Nanak College, Dehradun · H.N.B. Uttarakhand Medical Education University', '2027 · Pursuing', ''],
            ['Class XII', 'R K S Women’s Inter College, Bihar Board', '2019', '60%'],
            ['Class X', 'Girls High School, Bihar Board', '2017', '73%'],
        ],
        'achievements' => [
            ['NEET Qualifier — Highly competitive selection', ['Qualified the NEET examination, in which only 56% of the 22 lakh candidates who appeared were selected.', 'Demonstrated strong aptitude, preparation and performance under competitive conditions.']],
            ['CBCAT Qualifier', ['Qualified the CBCAT examination, in which only 17% of the 147 candidates were selected.']],
            ['Clinical Experience — Altrus Hospital (1 month, GNM 1st Year clinical training)', [
                'Assisted in monitoring patients’ vital signs (BP, pulse, temperature and respiration).',
                'Learned basic patient care and hygiene.',
                'Practised proper hand hygiene and infection control.',
                'Observed medication administration under nursing supervision.',
                'Learned bed making and patient positioning.',
                'Observed wound dressing procedures.',
                'Learned patient communication and nursing documentation.',
                'Gained practical knowledge of hospital wards and patient care.',
            ]],
            ['Academic Experience — Guru Nanak College, Dehradun (GNM Nursing Programme)', ['Completed practical learning in college and gained knowledge of patient assessment and nursing care.', 'Participated in academic seminars and healthcare activities.', 'Demonstrated dedication, teamwork and a willingness to learn during clinical practice.']],
        ],
        'certifications' => [['Certificate in Cyber Crime', ''], ['Certificate in Data Analytics', '']],
        'skills' => [], // her CV has no skills section
        'languages' => [],
        'interests' => ['Patient care and nursing practice; learning new clinical techniques', 'Health and fitness awareness; yoga and meditation', 'Reading medical and healthcare articles and research papers on health or sport', 'Playing outdoor sports'],
        'activities' => [],
        'personal' => ['Father’s name' => 'Mr. Subodh Kumar Ray', 'Mother’s name' => 'Mrs. Meera Devi', 'Date of birth' => '15/11/2002', 'Gender' => 'Female', 'Nationality' => 'Indian'],
    ],
    [
        'id' => 6, 'name' => 'Sukhleenpreet Kaur', 'photo' => 'sukhleen.jpg', 'cv' => 'Sukhleenpreet-Kaur-CV.pdf',
        'passport' => 'Sukhleen-Passport.pdf',
        'program' => 'BPT', 'headline' => 'Physiotherapy Student',
        'phone' => '9988224047', 'email' => 'sukhleenpreetkaursandhu99@gmail.com', 'location' => 'B/9-206, Preet Nagar, Pathankot',
        'summary' => 'Motivated Bachelor of Physiotherapy student with a strong interest in healthcare, rehabilitation, and patient-centred care. Eager to develop clinical knowledge, practical skills, and professional communication abilities while contributing positively to healthcare environments and continuously learning as a future physiotherapy professional.',
        'focus' => 'Global Physiotherapy with AI, Robotics and Machine Learning in German — Advanced Technology',
        'education' => [
            ['BPT, First Year', 'Global Institute of Physiotherapy', 'Currently pursuing', ''],
            ['Class XII, Science (PCB)', 'Himachal Pradesh Board of School Education', '2025', '81.3%'],
            ['Class X (CBSE)', 'Brookfield International School, Sheikpura, SAS Nagar, Punjab', '2023', '71.8%'],
        ],
        'achievements' => [['CBCAT — Qualified', ['Selection rate: 17% · Candidates: 147']]],
        'certifications' => [['Application of AI in Healthcare', 'SimpliLearn']],
        'skills' => ['Effective Communication', 'Strong Interpersonal Skills', 'Professional Oral and Written Communication', 'Empathetic, Patient-Centred Communication', 'Adaptability and Willingness to Learn'],
        'languages' => ['German (speaking and writing)'],
        'interests' => ['Physiotherapy and rehabilitation', 'Human anatomy and physiology', 'Patient care'],
        'activities' => ['Photography and filming', 'Public speaking', 'Creative writing and storytelling'],
        'personal' => [],
    ],
    [
        'id' => 23, 'name' => 'Sukhmeet Kaur', 'photo' => 'sukhmeet-kaur.jpg', 'cv' => 'Sukhmeet-Kaur-CV.pdf',
        'passport' => 'Sukhmeet-Kaur-Passport.pdf',
        'program' => 'BPT', 'headline' => 'BPT Student · Physiotherapy',
        'phone' => '9815309953', 'email' => 'meetsukh0704@gmail.com', 'location' => 'H. No. B-15/259, Sunder Nagar, Pathankot – 145001',
        'summary' => 'Motivated and compassionate Bachelor of Physiotherapy (BPT) student at Guru Nanak College, Dehradun, with a strong interest in rehabilitation and patient care. Aspires to become a proficient and compassionate physiotherapist, combining sound technical knowledge with clinical expertise. Eager to gain practical experience, enhance professional skills and contribute to improving patients’ mobility, recovery and overall quality of life.',
        'education' => [
            ['Bachelor of Physiotherapy (B.P.T.)', 'Guru Nanak College, Dehradun · H.N.B. Uttarakhand Medical Education University (HNBUMU)', 'Pursuing', ''],
            ['Class XII', 'M.S. Public School, HP Board', '2026', ''],
            ['Class X', 'Christ the King Convent School, ICSE Board', '2024', ''],
        ],
        'achievements' => [
            ['CBCAT Qualifier', ['Qualified the CBCAT examination, in which only 17% of the 147 candidates were selected.', 'Demonstrated strong aptitude and preparation under competitive conditions.']],
            ['Clinical and Academic Experience — Guru Nanak College, Dehradun (BPT Programme)', ['Completed practical learning in college and gained knowledge of patient assessment and rehabilitation.', 'Participated in academic seminars and healthcare activities.', 'Demonstrated dedication, teamwork and a willingness to learn during clinical practice.']],
        ],
        'certifications' => [],
        'skills' => ['Human anatomy and physiology (basic)', 'Patient care and rehabilitation', 'Patient assessment and evaluation', 'Therapeutic exercises', 'Basic manual therapy techniques', 'Basic electrotherapy',
                     'Communication and interpersonal skills', 'Teamwork and collaboration', 'Problem-solving and critical thinking', 'Time management and adaptability', 'Empathy and compassion', 'Willingness to learn clinical skills'],
        'languages' => [],
        'interests' => ['Learning new physiotherapy and rehabilitation techniques', 'Health and fitness awareness, yoga and meditation', 'Reading medical articles and research papers on health and sport', 'Playing outdoor sports'],
        'activities' => [],
        'personal' => ['Father’s name' => 'Mr. Surinder Singh', 'Mother’s name' => 'Mrs. Satwant Kaur', 'Date of birth' => '04/12/2007', 'Gender' => 'Female', 'Nationality' => 'Indian', 'Place' => 'Dehradun'],
    ],
    [
        'id' => 7, 'name' => 'Tenzin Tsephel', 'photo' => 'tenzin.jpg', 'cv' => 'Tenzin-Tsephel-CV.pdf',
        'passport' => 'Tenzin-Passport.pdf',
        'program' => 'GNM', 'headline' => 'GNM Nursing Student · Healthcare',
        'phone' => '70853 52913', 'email' => 'ttenzintsephel@gmail.com', 'location' => 'Miao, Arunachal Pradesh',
        'linkedin' => 'https://linkedin.com/in/tenzin-tsephel-9784ab438',
        'summary' => 'To build a successful and fulfilling career in the nursing profession by acquiring strong clinical knowledge, practical skills, and professional competence through my GNM Nursing program at Guru Nanak College, Dehradun. I aspire to provide safe, compassionate, and patient-centred care while maintaining high standards of professionalism, ethics, and responsibility. I am committed to continuous learning and professional development, with the goal of becoming a skilled and dedicated nursing professional who contributes effectively to quality healthcare.',
        'education' => [
            ['GNM Nursing', 'Guru Nanak College, Dehradun', 'Pursuing', ''],
            ['Class 12th (Arts), CBSE', 'Tibetan Children’s School, Gopalpur', '2026', '71.6%'],
            ['Class 10th, CBSE', 'Tibetan Children’s School, Gopalpur', '2024', '64%'],
        ],
        'achievements' => [['CBCAT — Qualified', ['Selection rate: 17% · Candidates: 147']]],
        'certifications' => [],
        'skills' => ['Patient Care & Hygiene', 'Basic Nursing Procedures', 'First Aid & Emergency Response', 'Patient Communication', 'Clinical Observation', 'Team Collaboration & Communication'],
        'languages' => [],
        'interests' => ['Clinical Skill Development', 'Counselling & Communication', 'Research & Continuous Learning', 'Learning new things'],
        'activities' => ['Filming & Photography', 'Dancing', 'Art and Crafts'],
        'personal' => [],
    ],
    [
        'id' => 25, 'name' => 'Vansh Khatkar', 'photo' => 'vansh-khatkar.jpg', 'cv' => 'Vansh-Khatkar-CV.pdf',
        'program' => 'GNM', 'headline' => 'GNM Student · Global Batch',
        'phone' => '+91 72064 30407', 'email' => 'vanshkhatkar0037@gmail.com', 'location' => 'Karnal, Haryana',
        'summary' => 'A dedicated and compassionate first-year GNM student at Guru Nanak College, aspiring to build a successful career in the global healthcare sector. I aim to develop strong clinical knowledge, patient-care skills, communication abilities and professional competence through academic learning, practical exposure and continuous skill development. I am eager to gain experience in diverse healthcare environments, understand national and international healthcare practices, and contribute to quality, ethical and patient-centred care while preparing myself for future opportunities in the global medical and healthcare industry.',
        'education' => [
            ['General Nursing and Midwifery (GNM) — Global Batch', 'Guru Nanak College, Dehradun — developing professional nursing, patient-care, communication and clinical skills for a career in the global healthcare sector', '2026 – Present', ''],
            ['Senior Secondary (12th) — PCB', 'Jat Shining Star Public School, Kaithal, Haryana', '2025 – 2026', '67%'],
            ['Secondary School (10th)', 'Jat Shining Star Public School, Kaithal, Haryana', '2024', '78%'],
        ],
        'achievements' => [
            ['CBCAT Qualifier', ['Qualified the CBCAT examination, in which only 17% of the 147 candidates were selected.']],
            ['Sports Achievement (2025)', ['Participated in inter-school district-level sports competitions and secured winning positions, demonstrating strong teamwork, discipline, dedication and competitive spirit.']],
            ['National-Level Taekwondo Achievement', ['Participated in and won a national-level Taekwondo competition.']],
        ],
        'certifications' => [],
        'skills' => ['Strong oral and written professional communication', 'German language proficiency', 'Foreign language skills', 'Interpersonal skills', 'Medical research skills', 'MS Word, Excel, PowerPoint', 'Virtual and practical learning', 'Healthcare awareness'],
        'languages' => ['Hindi', 'English', 'German'],
        'interests' => ['Public speaking and communication', 'Sports and physical fitness', 'Community health and awareness', 'Learning foreign languages', 'Global healthcare practices', 'Volunteering and social activities'],
        'activities' => [],
        'personal' => [],
    ],
    [
        'id' => 8, 'name' => 'Vidhi Saredia', 'photo' => 'vidhi-saredia.jpg', 'cv' => 'Vidhi-Saredia-CV.pdf',
        'passport' => 'Vidhi-Saredia-Passport.pdf',
        'program' => 'GNM', 'headline' => 'GNM Nursing Student',
        'phone' => '9466081691', 'email' => 'vsaredia@gmail.com', 'location' => 'Ashoka Garden Colony, Kaithal, Haryana',
        'summary' => 'A dedicated and motivated General Nursing and Midwifery (GNM) student seeking to build a strong foundation in nursing practice, human anatomy, physiology and patient care. I aim to apply my communication, teamwork and patient-care skills to support individuals, promote health and contribute positively to a healthcare team, while continuously learning and growing as a compassionate nursing professional.',
        'education' => [
            ['General Nursing and Midwifery (GNM)', 'Guru Nanak College, Dehradun, Uttarakhand', 'Pursuing', ''],
            ['Class 12th', 'Little Flower Visitation Convent School, Kaithal, Haryana', '', '76.9%'],
            ['Class 10th', 'Little Flower Visitation Convent School, Kaithal, Haryana', '', '75.6%'],
        ],
        'achievements' => [['CBCAT — Qualified', ['Selection rate: 17% · Candidates: 147']]],
        'certifications' => [['AI and Healthcare', 'Simplilearn certificate course']],
        'skills' => ['Communication and interpersonal skills', 'Teamwork and cooperation', 'Personal presentation and public speaking', 'Basic computer skills', 'Time management', 'Adaptability and willingness to learn', 'Patient care orientation'],
        'languages' => ['English', 'Hindi', 'Punjabi', 'German'],
        'interests' => ['Patient care and nursing services', 'Community health and health education', 'Nursing and healthcare', 'Human anatomy and physiology'],
        'activities' => [],
        'personal' => [],
    ],
    [
        'id' => 9, 'name' => 'Yashika Saini', 'photo' => 'yashika-saini.jpg', 'cv' => 'Yashika-Saini-CV.pdf',
        'passport' => 'Yashika-Saini-Passport.pdf',
        'program' => 'BSc Nursing', 'headline' => 'BSc Nursing Student',
        'phone' => '7696636251', 'email' => 'yashikasaini.1907@gmail.com', 'location' => '101, Saini Vihar Phase 5, Zirakpur 140604, Punjab',
        'summary' => 'A dedicated and motivated BSc Nursing student seeking to build a strong foundation in human anatomy, physiology and patient care. I aim to apply my communication, teamwork and patient-care orientation to help individuals recover, manage illness and lead healthier lives, while continuously learning and growing as a compassionate nursing professional.',
        'education' => [
            ['BSc Nursing', 'Guru Nanak College, Dehradun, Uttarakhand', 'Pursuing', ''],
            ['Class 12th', 'Government Senior Secondary School, Nangaldhoor, Pathankot', '', '84%'],
            ['Class 10th', 'Mount Carmel School, Chandigarh', '', '90%'],
        ],
        'achievements' => [['CBCAT — Qualified', ['Selection rate: 17% · Candidates: 147']]],
        'certifications' => [
            ['Introduction to Artificial Intelligence', 'Simplilearn SkillUp online course · 8 October 2026 · Certificate code: 10858708'],
            ['Business Analysis Basics', 'Simplilearn SkillUp online course · 9 October 2026 · Certificate code: 10862967'],
        ],
        'skills' => ['Communication and interpersonal skills', 'Teamwork and cooperation', 'Personal presentation and public speaking', 'Basic computer skills', 'Time management', 'Adaptability and willingness to learn', 'Patient care orientation and rehabilitation'],
        'languages' => ['English', 'Punjabi', 'German'],
        'interests' => ['Nursing and healthcare', 'Patient care and rehabilitation', 'Human anatomy and physiology', 'Fitness, exercise and healthy living'],
        'activities' => [],
        'personal' => [],
    ],
];

/* ------------------------------------------------------------------------------------------------ */
/* Everything below is the page design. You normally only edit the $STUDENTS list above.          */

header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: no-referrer');

/** "+91 98765 43210" → 987654XXXX (last 4 digits of every number hidden; several numbers separated by "·") */
function mask_phone(string $p): string
{
    return implode(' · ', array_map(function ($part) {
        $d = substr(preg_replace('/\D+/', '', $part), -10);
        return strlen($d) > 4 ? substr($d, 0, -4) . 'XXXX' : 'XXXX';
    }, explode('·', $p)));
}
/** jass.jia414@gmail.com → jaXXXXXX@gmail.com */
function mask_email(string $e): string
{
    $at = strrpos($e, '@');
    if ($at === false) return str_repeat('X', min(8, strlen($e)));
    return substr($e, 0, min(2, $at)) . 'XXXXXX' . substr($e, $at);
}
function slug(string $name): string
{
    $s = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $name), '-'));
    return $s !== '' ? $s : 'student';
}
function key_of(array $s): string { return slug($s['name']) . '-' . $s['id']; }
function profile_url(array $s): string { return 'student-profile.php?student=' . rawurlencode(key_of($s)); }
function cv_url(array $s, bool $download = false): string { return 'student-profile.php?cv=' . rawurlencode(key_of($s)) . ($download ? '&download=1' : '') . file_version(cv_path($s)); }
// adds "&v=<last changed time>" so a replaced CV or passport file shows up at once instead of an old saved copy
function file_version(?string $path): string { return $path ? '&v=' . filemtime($path) : ''; }
function photo_url(array $s): string { return 'assets/images/students/' . rawurlencode(basename((string) ($s['photo'] ?? ''))); }
function cv_path(array $s): ?string
{
    $f = basename((string) ($s['cv'] ?? ''));
    return ($f !== '' && is_file(CV_DIR . $f)) ? CV_DIR . $f : null;
}
function passport_path(array $s): ?string
{
    $f = basename((string) ($s['passport'] ?? ''));
    return ($f !== '' && is_file(PASSPORT_DIR . $f)) ? PASSPORT_DIR . $f : null;
}
function passport_url(array $s, bool $download = false): string { return 'student-profile.php?passport=' . rawurlencode(key_of($s)) . ($download ? '&download=1' : '') . file_version(passport_path($s)); }
/** Per-PDF crop/rotation rules so every student passport renders upright and horizontal without blur. */
function passport_spec(array $s): array
{
    $f = basename((string) ($s['passport'] ?? ''));
    $specs = [
        'Anjal-Rakhal-Passport.pdf'   => ['cover' => 'pdf1', 'pages' => [2 => ['x' => [0.015, 0.985], 'y' => [0.482, 0.992]]]],
        'Arif-Faizal-Passport.pdf'    => ['pages' => [1 => ['y' => [0.258, 0.742]], 2 => ['y' => [0.268, 0.732]]]],
        'Arpita-Kashyap-Passport.pdf' => ['pages' => [1 => ['y' => [0.270, 0.730]], 2 => ['y' => [0.270, 0.730]]]],
        'Arshdeep-Singh-Passport.pdf' => ['pages' => [1 => ['x' => [0.022, 0.978], 'y' => [0.476, 0.984]], 2 => ['x' => [0.022, 0.978], 'y' => [0.482, 0.984]]]],
        'Bhakti-Passport.pdf'         => ['pages' => [1 => ['rot' => -90]]],
        'Jasmeet-Kaur-Passport.pdf'   => ['pages' => [1 => ['x' => [0.015, 0.985], 'y' => [0.472, 0.952]], 2 => ['x' => [0.015, 0.985], 'y' => [0.480, 0.952]]]],
        'Mayuri-Passport.pdf'         => ['pages' => [1 => ['y' => [0.192, 0.814]], 2 => ['y' => [0.255, 0.745]]]],
        'Palakdeep-Kaur-Passport.pdf' => ['pages' => [1 => ['y' => [0.252, 0.748]], 2 => ['y' => [0.260, 0.745]]]],
        'Pushkar-Saini-Passport.pdf'  => ['pages' => [1 => ['y' => [0.0, 0.94]], 2 => ['y' => [0.0, 0.94]]]],
        'Rajni-Kumari-Passport.pdf'   => ['pages' => [1 => ['y' => [0.240, 0.760]], 2 => ['y' => [0.260, 0.745]]]],
        'Sukhmeet-Kaur-Passport.pdf'  => ['pages' => [2 => ['x' => [0.01, 0.99], 'y' => [0.495, 0.985]]]],
        'Vidhi-Saredia-Passport.pdf'  => ['pages' => [1 => ['rot' => -90], 2 => ['rot' => -90]]],
        'Yashika-Saini-Passport.pdf'  => ['pages' => [1 => ['rot' => -90], 2 => ['rot' => -90]]],
    ];
    return $specs[$f] ?? [];
}
/** ['type' => 'file'|'youtube', 'src' => url, 'demo' => bool] */
function video_of(array $s): array
{
    $v = trim((string) ($s['video'] ?? ''));
    $demo = $v === '';
    if ($demo) $v = DEMO_VIDEO;
    if (preg_match('~(?:youtube\.com/(?:watch\?v=|embed/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{11})~', $v, $m)) {
        return ['type' => 'youtube', 'src' => 'https://www.youtube-nocookie.com/embed/' . $m[1] . '?rel=0', 'demo' => $demo];
    }
    return ['type' => 'file', 'src' => $v, 'demo' => $demo];
}
/** send a PDF from a private folder, shown in the browser or downloaded */
function send_pdf(string $path, string $name): void
{
    try {
        if (!rate_limit('sp-pdf:' . client_ip(), 120, 600)) {
            http_response_code(429); header('Content-Type: text/plain; charset=utf-8'); echo 'Too many requests. Please slow down.'; exit;
        }
    } catch (Throwable $e) {}
    $mode = !empty($_GET['download']) ? 'attachment' : 'inline';
    header('Content-Type: application/pdf');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header("Content-Security-Policy: default-src 'none'");
    header('Content-Disposition: ' . $mode . '; filename="' . $name . '"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, max-age=3600');
    readfile($path);
    exit;
}
function find_student(array $all, string $param): ?array
{
    $id = preg_match('/(?:^|-)(\d+)$/', $param, $m) ? (int) $m[1] : 0;
    foreach ($all as $i => $s) if ((int) $s['id'] === $id) return $s + ['_index' => $i];
    return null;
}
function class12(array $s): ?string
{
    foreach ($s['education'] ?? [] as $e) if (preg_match('/\b(XII|12)/i', $e[0]) && $e[3] !== '') return $e[3];
    return null;
}

/* ---------- CV file: view in the browser or download ---------- */
if (isset($_GET['cv'])) {
    $s = find_student($STUDENTS, (string) $_GET['cv']);
    $path = $s && SHOW_CV ? cv_path($s) : null; // CVs are not public while SHOW_CV is false
    if (!$path) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'CV not found.'; exit; }
    send_pdf($path, preg_replace('/[^A-Za-z0-9-]+/', '-', $s['name']) . '-CV.pdf');
}

/* ---------- passport file (the page-turning book loads it from here) ---------- */
if (isset($_GET['passport'])) {
    $s = find_student($STUDENTS, (string) $_GET['passport']);
    $path = $s ? passport_path($s) : null;
    if (!$path) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'Passport not found.'; exit; }
    send_pdf($path, preg_replace('/[^A-Za-z0-9-]+/', '-', $s['name']) . '-Passport.pdf');
}

/* ---------- "Need details" form: emails the request to ENQUIRY_TO ---------- */
start_session();
if (empty($_SESSION['sp_csrf'])) $_SESSION['sp_csrf'] = bin2hex(random_bytes(32));

if (isset($_GET['enquire'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $reply = function (int $code, array $body): never { http_response_code($code); echo json_encode($body); exit; };
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $reply(405, ['ok' => false, 'error' => 'Please use the form.']);
    if (!hash_equals($_SESSION['sp_csrf'], (string) ($_POST['csrf'] ?? ''))) $reply(400, ['ok' => false, 'error' => 'Your session has expired. Please reload the page and try again.']);
    if (trim((string) ($_POST['website'] ?? '')) !== '') $reply(200, ['ok' => true]); // hidden field only bots fill in

    $s = find_student($STUDENTS, (string) $_GET['enquire']);
    if (!$s) $reply(404, ['ok' => false, 'error' => 'Student not found.']);

    $name   = clean_str($_POST['name'] ?? '', 80);
    $mobile = preg_replace('/\D+/', '', clean_str($_POST['mobile'] ?? '', 20));
    if (strlen($mobile) === 12 && str_starts_with($mobile, '91')) $mobile = substr($mobile, 2);
    $email  = clean_str($_POST['email'] ?? '', 120);
    $reason = clean_str(str_replace(["\r\n", "\r"], "\n", (string) ($_POST['reason'] ?? '')), 1000);
    $errors = [];
    if (mb_strlen($name) < 2) $errors['name'] = 'Please enter your name.';
    if (!valid_mobile($mobile)) $errors['mobile'] = 'Please enter a valid 10-digit mobile number.';
    if (!mail_clean_addr($email)) $errors['email'] = 'Please enter a valid email address.';
    if (mb_strlen($reason) < 5) $errors['reason'] = 'Please tell us why you need the details.';
    if ($errors) $reply(422, ['ok' => false, 'error' => 'Please check the highlighted fields.', 'fields' => $errors]);

    // at most 5 requests an hour from one visitor
    try { $allowed = rate_limit('student-enquiry:' . client_ip(), 5, 3600); }
    catch (Throwable $e) {
        $_SESSION['sp_enq'] = array_values(array_filter($_SESSION['sp_enq'] ?? [], fn($t) => $t > time() - 3600));
        $allowed = count($_SESSION['sp_enq']) < 5;
        $_SESSION['sp_enq'][] = time();
    }
    if (!$allowed) $reply(429, ['ok' => false, 'error' => 'Too many requests. Please try again in an hour.']);

    $profile = rtrim((string) cfg('base_url'), '/') . '/' . profile_url($s);
    $facts = [
        'Student'       => $s['name'] . ' · ' . $s['program'],
        'Profile'       => $profile,
        'Requested by'  => $name,
        'Mobile'        => '+91 ' . $mobile,
        'Email'         => $email,
        'Reason'        => $reason,
        'Sent'          => date('d M Y, g:i A') . ' (IST)',
    ];
    $text = "A visitor asked for the full details of {$s['name']}.\n\n";
    foreach ($facts as $k => $v) $text .= "$k: $v\n";
    $text .= "\nReply to this email to answer $name.\n";
    $inner = '<tr><td style="padding:4px 24px 0;font-size:14px;color:#334155">A visitor asked for the CV and contact details of <b>' . h($s['name']) . '</b>.</td></tr>'
        . mail_facts_table($facts, 'Requested by')
        . '<tr><td style="padding:18px 24px 24px">' . mail_button($profile, 'Open student profile') . '<div style="font-size:12px;color:#5b6b82;margin-top:8px">Reply to this email to answer ' . h($name) . '.</div></td></tr>';
    $html = mail_layout('Student details request', $s['name'], $inner, 'Sent from the "Need details" form on the student profile page.');

    $r = send_mail([ENQUIRY_TO], "Details request: {$s['name']} — from $name", $html, $text, $email);
    app_log($r['ok'] ? 'Student details request sent' : 'Student details request NOT sent', ['student' => $s['name'], 'error' => $r['error']]);
    if (!$r['ok']) $reply(502, ['ok' => false, 'error' => 'Sorry, we could not send your request right now. Please try again in a few minutes.']);
    $reply(200, ['ok' => true]);
}

/* ---------- find the requested student ---------- */
$param = trim((string) ($_GET['student'] ?? ''));
$student = null;
if ($param !== '') {
    $student = find_student($STUDENTS, $param);
    if ($student) {
        if ($param !== key_of($student)) { header('Location: ' . profile_url($student), true, 301); exit; }
    } else {
        http_response_code(404);
    }
}
$title = $student ? $student['name'] : ($param !== '' ? 'Student not found' : 'Meet our students');

$programs = array_values(array_unique(array_map(fn($s) => (string) $s['program'], $STUDENTS)));
$programName = ['BPT' => 'Physiotherapy (BPT)', 'GNM' => 'Nursing (GNM)', 'BSc Nursing' => 'BSc Nursing'];
$certTotal = array_sum(array_map(fn($s) => count($s['certifications'] ?? []), $STUDENTS));
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= h($title) ?> · Career Buddy College+</title>
<link rel="icon" href="assets/images/cbc-logo-mark.png">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=Fraunces:ital,opsz,wght@0,9..144,600;1,9..144,500&display=swap">
<style>
:root{
  --ink:#0b1526;--bg:#f4f6fb;--card:#fff;--line:#e7ebf3;--text:#0f172a;--text2:#334155;--muted:#667085;
  --green:#249038;--green2:#57c785;--green-soft:#e8f5ec;--lime:#e8e008;--amber:#a16a00;--amber-soft:#fff4d6;--blue:#2c5cc5;--blue-soft:#edf2ff;--violet:#6d4bc7;--violet-soft:#f1ecff;
  --r:20px;--shadow:0 1px 2px rgba(15,23,42,.04),0 10px 30px -12px rgba(15,23,42,.12);
}
*{box-sizing:border-box}
html{scroll-behavior:smooth}
body{margin:0;font-family:Outfit,system-ui,sans-serif;background:var(--bg);color:var(--text);line-height:1.55;-webkit-font-smoothing:antialiased}
body.noscroll{overflow:hidden}
a{color:inherit;text-decoration:none}
img{display:block}
.serif{font-family:Fraunces,Georgia,serif;font-weight:600;letter-spacing:-.01em}
.wrap{max-width:1160px;margin:0 auto;padding:0 22px}

/* top bar */
.bar{position:sticky;top:0;z-index:30;background:rgba(11,21,38,.88);backdrop-filter:blur(12px);-webkit-backdrop-filter:blur(12px);border-bottom:1px solid rgba(255,255,255,.06)}
.bar .wrap{display:flex;align-items:center;gap:12px;height:62px;color:#fff}
.bar img{width:34px;height:34px;border-radius:9px}
.bar .brand{font-weight:600;font-size:1.02rem;white-space:nowrap}.bar .brand b{color:var(--lime)}
.bar .crumb{margin-left:auto;display:flex;gap:8px}
.bar .crumb a{white-space:nowrap;color:#fff;padding:7px 14px;border-radius:99px;background:rgba(255,255,255,.08);font-size:.88rem;transition:background .2s}
.bar .crumb a:hover{background:rgba(255,255,255,.16)}

/* buttons */
.btn{display:inline-flex;align-items:center;gap:8px;border:0;cursor:pointer;font:inherit;font-weight:600;padding:12px 20px;border-radius:99px;transition:transform .2s,box-shadow .2s,background .2s;white-space:nowrap}
.btn:hover{transform:translateY(-2px)}
.btn--green{background:var(--green);color:#fff}.btn--green:hover{box-shadow:0 10px 22px -8px rgba(36,144,56,.65)}
.btn--ghost{background:var(--bg);color:var(--text2)}.btn--ghost:hover{background:var(--green-soft);color:var(--green)}
.btn--white{background:#fff;color:var(--ink)}
.btn svg{width:18px;height:18px}

/* hero (list) */
.hero{position:relative;overflow:hidden;background:var(--ink);color:#fff;padding:60px 0 118px}
.hero::before,.hero::after{content:"";position:absolute;border-radius:50%;filter:blur(70px);opacity:.55}
.hero::before{width:520px;height:520px;background:radial-gradient(circle,#249038,transparent 70%);top:-220px;right:-120px}
.hero::after{width:420px;height:420px;background:radial-gradient(circle,#2c5cc5,transparent 70%);bottom:-260px;left:-120px}
.hero .wrap{position:relative;z-index:1;display:grid;grid-template-columns:1.2fr 1fr;gap:30px;align-items:center}
.eyebrow{display:inline-flex;align-items:center;gap:8px;font-size:.8rem;font-weight:600;letter-spacing:.12em;text-transform:uppercase;color:var(--lime);background:rgba(232,224,8,.1);padding:6px 12px;border-radius:99px}
.hero h1{font-size:clamp(2.2rem,5vw,3.5rem);line-height:1.05;margin:18px 0 12px}
.hero h1 em{font-style:italic;color:var(--green2)}
.hero p.lead{max-width:540px;color:#c7d2e4;font-size:1.06rem;margin:0}
.stats{display:grid;grid-template-columns:repeat(3,auto);gap:14px;margin-top:28px;justify-content:start}
.stat{background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.1);border-radius:16px;padding:14px 20px}
.stat b{display:block;font-size:1.8rem;line-height:1.1}.stat span{font-size:.85rem;color:#b9c4d8}
.faces{position:relative;height:300px}
.faces img{position:absolute;width:var(--s);height:var(--s);left:var(--x);top:var(--y);border-radius:50%;object-fit:cover;border:4px solid rgba(255,255,255,.9);box-shadow:0 18px 40px -14px rgba(0,0,0,.6);animation:float 6s ease-in-out infinite;animation-delay:var(--d)}

/* toolbar */
.toolbar{position:relative;z-index:2;margin-top:-56px;background:var(--card);border-radius:var(--r);box-shadow:var(--shadow);padding:16px;display:flex;flex-wrap:wrap;gap:12px;align-items:center}
.search{flex:1 1 260px;display:flex;align-items:center;gap:10px;background:var(--bg);border-radius:14px;padding:0 14px;border:1px solid transparent;transition:border-color .2s,background .2s}
.search:focus-within{border-color:var(--green);background:#fff}
.search input{flex:1;border:0;background:none;font:inherit;padding:12px 0;outline:none;color:var(--text);min-width:0}
.chips{display:flex;gap:8px;flex-wrap:wrap}
.chip{border:1px solid var(--line);background:#fff;border-radius:99px;padding:8px 14px;font:inherit;font-size:.88rem;cursor:pointer;color:var(--text2);transition:all .2s}
.chip:hover{border-color:var(--green);color:var(--green)}
.chip.is-on{background:var(--ink);border-color:var(--ink);color:#fff}

/* student cards */
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:22px;margin:30px 0 70px}
.scard{position:relative;background:var(--card);border-radius:var(--r);box-shadow:var(--shadow);overflow:hidden;display:flex;flex-direction:column;
  transition:transform .3s cubic-bezier(.2,.8,.2,1),box-shadow .3s;animation:rise .6s cubic-bezier(.2,.8,.2,1) both;animation-delay:calc(var(--i)*60ms)}
.scard:hover{transform:translateY(-6px);box-shadow:0 24px 50px -20px rgba(15,23,42,.35)}
.scard .cover{height:86px;background:linear-gradient(135deg,var(--c1),var(--c2))}
.scard .ph{width:108px;height:108px;border-radius:50%;margin:-58px auto 0;border:5px solid #fff;box-shadow:0 8px 20px -8px rgba(0,0,0,.3);overflow:hidden;background:#fff;transition:transform .3s}
.scard:hover .ph{transform:scale(1.06) rotate(-2deg)}
.scard .ph img{width:100%;height:100%;object-fit:cover}
.scard .body{padding:14px 20px 20px;text-align:center;display:flex;flex-direction:column;flex:1}
.scard h3{margin:4px 0 0;font-size:1.22rem}
.scard .prog{color:var(--muted);font-size:.88rem}
.scard .tags{display:flex;flex-wrap:wrap;gap:6px;justify-content:center;margin:12px 0 14px;flex:1;align-content:flex-start}
.scard .tags span{font-size:.75rem;background:var(--bg);color:var(--text2);padding:4px 10px;border-radius:99px}
.scard .facts{display:grid;grid-template-columns:1fr 1fr;border-top:1px solid var(--line);padding-top:12px;font-size:.78rem;color:var(--muted)}
.scard .facts b{display:block;color:var(--text);font-size:1rem}
.cta{margin-top:14px;display:flex;justify-content:space-between;align-items:center;font-weight:600;font-size:.92rem;color:var(--green)}
.cta i{font-style:normal;transition:transform .25s}.scard:hover .cta i{transform:translateX(5px)}
.noresults{display:none;text-align:center;color:var(--muted);padding:40px 0 80px}

.pill{display:inline-flex;align-items:center;gap:6px;padding:4px 12px;border-radius:99px;font-size:.78rem;font-weight:600;white-space:nowrap;background:var(--green-soft);color:var(--green)}
.pill::before{content:"";width:7px;height:7px;border-radius:50%;background:currentColor}
.scard .pill{position:absolute;top:12px;right:12px;background:rgba(255,255,255,.94)}

/* profile */
.pcover{position:relative;height:230px;background:var(--ink);overflow:hidden}
.pcover::before{content:"";position:absolute;inset:0;background:radial-gradient(600px 300px at 85% 0%,rgba(36,144,56,.75),transparent 70%),radial-gradient(500px 260px at 10% 120%,rgba(44,92,197,.6),transparent 70%)}
.pcover::after{content:"";position:absolute;inset:0;background-image:radial-gradient(rgba(255,255,255,.12) 1px,transparent 1px);background-size:22px 22px;-webkit-mask-image:linear-gradient(#000,transparent);mask-image:linear-gradient(#000,transparent)}
.phead{position:relative;z-index:2;margin-top:-110px;background:var(--card);border-radius:var(--r);box-shadow:var(--shadow);padding:26px 30px;display:grid;grid-template-columns:auto 1fr auto;gap:28px;align-items:center;animation:rise .6s both}
.phead .ph{width:156px;height:156px;border-radius:50%;border:6px solid #fff;box-shadow:0 14px 30px -10px rgba(0,0,0,.35);overflow:hidden;margin-top:-74px;background:#fff}
.phead .ph img{width:100%;height:100%;object-fit:cover}
.phead h1{margin:0;font-size:clamp(1.9rem,4vw,2.7rem);line-height:1.1}
.phead .sub{color:var(--muted);margin:6px 0 0}
.contact{display:flex;gap:8px;flex-wrap:wrap;margin-top:14px}
.contact a,.contact span{display:inline-flex;align-items:center;gap:6px;font-size:.85rem;padding:7px 12px;border-radius:99px;background:var(--bg);color:var(--text2);transition:background .2s,color .2s}
.contact a:hover{background:var(--green-soft);color:var(--green)}
.pside{display:flex;flex-direction:column;gap:10px;align-items:stretch}

.tiles{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-top:20px}
.tile{background:var(--card);border-radius:18px;box-shadow:var(--shadow);padding:18px 20px;animation:rise .6s both;animation-delay:calc(var(--i)*80ms);display:flex;gap:14px;align-items:center}
.tile .ti{width:46px;height:46px;border-radius:14px;display:grid;place-items:center;font-size:1.3rem;background:var(--tbg);flex:none}
.tile span{font-size:.76rem;color:var(--muted);text-transform:uppercase;letter-spacing:.06em;font-weight:500;display:block}
.tile b{display:block;font-size:1.35rem;line-height:1.2}

/* CBCAT banner */
.cbcat{margin-top:20px;border-radius:var(--r);padding:20px 26px;color:#fff;background:linear-gradient(120deg,#17692a,#249038 55%,#57c785);display:flex;gap:22px;align-items:center;flex-wrap:wrap;box-shadow:var(--shadow);position:relative;overflow:hidden}
.cbcat::after{content:"";position:absolute;right:-40px;top:-60px;width:220px;height:220px;border-radius:50%;background:rgba(255,255,255,.1)}
.cbcat .medal{font-size:2.2rem}
.cbcat h2{margin:0;font-size:1.25rem}.cbcat p{margin:2px 0 0;opacity:.9}
.cbcat .nums{margin-left:auto;display:flex;gap:26px;position:relative;z-index:1}
.cbcat .nums b{display:block;font-size:1.8rem;line-height:1}.cbcat .nums small{opacity:.85}

/* content */
.layout{display:grid;grid-template-columns:1fr 360px;gap:22px;margin:22px 0 40px;align-items:start}
.card{background:var(--card);border-radius:var(--r);box-shadow:var(--shadow);padding:24px 26px;margin-bottom:22px;animation:rise .6s cubic-bezier(.2,.8,.2,1) both .15s}
.card h2{display:flex;align-items:center;gap:12px;margin:0 0 18px;font-size:1.15rem}
.card h2 .ic{width:38px;height:38px;border-radius:12px;display:grid;place-items:center;background:var(--green-soft);font-size:1.1rem;flex:none}
.summary{font-size:1.04rem;color:var(--text2);margin:0;position:relative;padding-left:22px}
.summary::before{content:"“";position:absolute;left:-4px;top:-14px;font-family:Fraunces,serif;font-size:3rem;color:var(--green);line-height:1}
.focus{margin:16px 0 0;padding:12px 16px;border-radius:14px;background:var(--blue-soft);color:var(--blue);font-weight:500}

.edu{list-style:none;margin:0;padding:0;position:relative}
.edu::before{content:"";position:absolute;left:19px;top:10px;bottom:10px;width:2px;background:var(--line)}
.edu li{position:relative;display:grid;grid-template-columns:40px 1fr auto;gap:14px;padding-bottom:18px}
.edu li:last-child{padding-bottom:0}
.edu .dot{width:40px;height:40px;border-radius:50%;display:grid;place-items:center;background:#fff;border:2px solid var(--line);font-size:1.05rem;position:relative}
.edu li:first-child .dot{border-color:var(--green);background:var(--green-soft)}
.edu b{display:block}.edu small{color:var(--muted);display:block}
.edu .yr{font-size:.8rem;color:var(--green);font-weight:600}
.score{align-self:center;font-weight:700;font-size:1.05rem;color:var(--green);background:var(--green-soft);padding:6px 12px;border-radius:12px}

.ach{display:grid;gap:14px}
.ach div{padding:16px 18px;border-radius:16px;background:linear-gradient(90deg,var(--amber-soft),#fff);border-left:4px solid #e2a300}
.ach b{display:block;margin-bottom:4px}
.ach ul{margin:0;padding-left:18px;color:var(--text2)}
.certs{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:12px}
.cert{display:flex;gap:12px;align-items:flex-start;padding:14px 16px;border-radius:16px;border:1px solid var(--line);transition:border-color .2s,transform .2s}
.cert:hover{border-color:var(--green);transform:translateY(-2px)}
.cert .ci{font-size:1.4rem}.cert b{display:block;line-height:1.3}.cert small{color:var(--muted)}
.tagcloud{display:flex;flex-wrap:wrap;gap:8px}
.tagcloud span{padding:8px 14px;border-radius:99px;font-size:.88rem;background:var(--bg);color:var(--text2);transition:background .2s,color .2s}
.tagcloud span:hover{background:var(--green-soft);color:var(--green)}
.tagcloud.lang span{background:var(--blue-soft);color:var(--blue)}
.tagcloud.int span{background:var(--violet-soft);color:var(--violet)}
.list{margin:0;padding-left:18px;color:var(--text2)}.list li{margin-bottom:6px}
.kv{display:grid;grid-template-columns:1fr 1fr;gap:14px 20px;margin:0}
.kv dt{font-size:.74rem;color:var(--muted);text-transform:uppercase;letter-spacing:.06em}.kv dd{margin:2px 0 0;font-weight:500}

.side{min-width:0}
.cvcard{padding:0;overflow:hidden}
.cvthumb{position:relative;display:block;height:300px;overflow:hidden;background:#e9edf5;cursor:pointer;border:0;width:100%;padding:0}
.cvthumb iframe{width:200%;height:600px;border:0;transform:scale(.5);transform-origin:0 0;pointer-events:none;background:#fff}
.cvthumb .ov{position:absolute;inset:0;display:grid;place-items:center;background:linear-gradient(transparent 40%,rgba(11,21,38,.75));opacity:.95;transition:opacity .2s}
.cvthumb .ov span{position:absolute;bottom:18px;left:50%;transform:translateX(-50%);color:#fff;font-weight:600;background:rgba(255,255,255,.16);backdrop-filter:blur(6px);padding:9px 16px;border-radius:99px;white-space:nowrap}
.cvthumb:hover .ov{opacity:1}
.cvbody{padding:18px 22px 22px}
.cvbody h2{margin-bottom:6px}
.cvbody p{margin:0 0 14px;color:var(--muted);font-size:.9rem}
.cvbody .btns{display:grid;gap:10px}
.cvbody .btn{justify-content:center}

.pager{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin:0 0 60px}
.pager a{display:flex;align-items:center;gap:14px;background:var(--card);border-radius:18px;box-shadow:var(--shadow);padding:14px 18px;transition:transform .25s}
.pager a:hover{transform:translateY(-3px)}
.pager a.next{justify-content:flex-end;text-align:right}
.pager img{width:48px;height:48px;border-radius:50%;object-fit:cover}
.pager small{display:block;color:var(--muted);font-size:.78rem}

/* "Need details" card + pop-up form */
.rqcard{background:linear-gradient(135deg,#0b1526,#1a2a44);color:#fff}
.rqcard h2 .ic{background:rgba(232,224,8,.14)}
.rqcard p{color:#c3cde0;font-size:.92rem;margin:0 0 14px}
.rqcard .btn{width:100%;justify-content:center}
.rqmodal{position:fixed;inset:0;z-index:110;background:rgba(6,12,24,.72);backdrop-filter:blur(5px);-webkit-backdrop-filter:blur(5px);display:grid;place-items:center;padding:16px;animation:fade .2s both}
.rqmodal[hidden]{display:none}
.rqbox{position:relative;width:min(480px,100%);max-height:calc(100vh - 32px);overflow:auto;background:var(--card);border-radius:18px;box-shadow:0 30px 80px rgba(0,0,0,.35);padding:24px}
.rqx{position:absolute;right:12px;top:10px;border:0;background:none;font-size:1.7rem;line-height:1;color:var(--muted);cursor:pointer;padding:4px 8px;border-radius:8px}
.rqx:hover{background:var(--line)}
.rqhead{display:flex;gap:14px;align-items:center;margin-bottom:16px;padding-right:28px}
.rqhead img{width:56px;height:56px;border-radius:50%;object-fit:cover;flex:none}
.rqhead h2{margin:0;font-size:1.25rem}.rqhead p{margin:2px 0 0;color:var(--muted);font-size:.88rem}
.fld{display:block;margin-bottom:12px}
.fld span{display:block;font-size:.82rem;font-weight:600;margin-bottom:5px}
.fld input,.fld textarea{width:100%;box-sizing:border-box;font:inherit;font-size:.95rem;padding:10px 12px;border:1.5px solid var(--line);border-radius:10px;background:#fff;color:inherit;resize:vertical}
.fld input:focus,.fld textarea:focus{outline:0;border-color:var(--green);box-shadow:0 0 0 3px rgba(36,144,56,.15)}
.fld em{display:none;font-style:normal;color:#c0392b;font-size:.8rem;margin-top:4px}
.fld.bad input,.fld.bad textarea{border-color:#e06a5c}.fld.bad em{display:block}
.hp{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}
.rqmsg{color:#c0392b;font-size:.88rem;margin:0 0 10px;min-height:0}
.rqsend{width:100%;justify-content:center}
.rqsend:disabled{opacity:.7;cursor:wait}
.rqdone{text-align:center;padding:10px 0 4px}.rqdone h3{margin:6px 0}.rqdone p{color:var(--muted);margin:0 0 16px}

/* PDF viewer */
.viewer{position:fixed;inset:0;z-index:100;background:rgba(6,12,24,.82);backdrop-filter:blur(6px);-webkit-backdrop-filter:blur(6px);display:none;flex-direction:column;padding:18px;animation:fade .25s both}
.viewer.is-open{display:flex}
.vbar{display:flex;align-items:center;gap:12px;color:#fff;max-width:1100px;width:100%;margin:0 auto 12px}
.vbar img{width:40px;height:40px;border-radius:50%;object-fit:cover;border:2px solid #fff}
.vbar b{font-size:1.05rem}.vbar small{display:block;color:#b9c4d8}
.vbar .sp{flex:1}
.vbar .x{width:44px;height:44px;border-radius:50%;border:0;background:rgba(255,255,255,.12);color:#fff;font-size:1.4rem;cursor:pointer}
.vbar .x:hover{background:rgba(255,255,255,.24)}
.vframe{flex:1;max-width:1100px;width:100%;margin:0 auto;border-radius:16px;overflow:hidden;background:#fff;box-shadow:0 30px 80px -20px rgba(0,0,0,.6);animation:pop .3s cubic-bezier(.2,.8,.2,1) both}
.vframe iframe{width:100%;height:100%;border:0;display:block}
.vfallback{display:none;padding:40px 24px;text-align:center;color:var(--text2)}

/* video */
.vwrap{position:relative;border-radius:16px;overflow:hidden;background:#0b1526;aspect-ratio:16/9;box-shadow:0 18px 40px -22px rgba(11,21,38,.6)}
.vwrap video,.vwrap iframe{position:absolute;inset:0;width:100%;height:100%;border:0;object-fit:cover;background:#0b1526}
.vplay{position:absolute;inset:0;border:0;cursor:pointer;display:grid;place-items:center;background:linear-gradient(180deg,rgba(11,21,38,.05),rgba(11,21,38,.55));transition:opacity .3s}
.vplay span{width:78px;height:78px;border-radius:50%;background:rgba(255,255,255,.95);display:grid;place-items:center;box-shadow:0 0 0 0 rgba(255,255,255,.5);animation:vpulse 2.2s infinite;transition:transform .25s}
.vplay span::after{content:"";margin-left:6px;border-style:solid;border-width:13px 0 13px 21px;border-color:transparent transparent transparent var(--green)}
.vplay:hover span{transform:scale(1.08)}
.vplay em{position:absolute;left:18px;top:16px;color:#fff;font-style:normal;font-weight:600;text-shadow:0 1px 8px rgba(0,0,0,.5)}
.vwrap.is-playing .vplay{opacity:0;pointer-events:none}
.tagdemo{margin-left:auto;font-size:.72rem;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:var(--amber);background:var(--amber-soft);padding:4px 10px;border-radius:99px}

/* passport book */
.passport{overflow:hidden;background:radial-gradient(900px 420px at 50% 0%,#1a2a44,#0b1526 70%);color:#fff;padding:26px 26px 22px}
.passport h2 .ic{background:rgba(232,224,8,.14)}
.ppsoon{display:flex;flex-direction:column;align-items:center;gap:6px;text-align:center;padding:30px 16px 18px;color:#b9c4d8}
.ppsoon b{color:#fff;font-size:1.15rem}
.passport .pphead{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:6px}
.passport .pphead h2{margin:0}
.passport .pphead p{margin:0;color:#b9c4d8;font-size:.92rem;flex-basis:100%}
.passport .pphead .acts{margin-left:auto;display:flex;gap:8px}
.passport .btn--ghost{background:rgba(255,255,255,.1);color:#fff}.passport .btn--ghost:hover{background:rgba(255,255,255,.2);color:#fff}
.ppstage{position:relative;display:flex;flex-direction:column;justify-content:center;align-items:center;padding:28px 0 18px;min-height:340px;user-select:none;-webkit-user-select:none;touch-action:pan-y}
.ppstage:fullscreen{background:radial-gradient(1200px 600px at 50% 10%,#1a2a44,#060c18 75%);padding:20px;flex-direction:column}
.ppbook{position:relative;flex:none;perspective:2800px;transition:transform .7s cubic-bezier(.645,.045,.355,1);cursor:pointer}
.ppbook::after{content:"";position:absolute;left:50%;top:0;bottom:0;width:40px;transform:translateX(-50%);background:linear-gradient(90deg,transparent,rgba(0,0,0,.28) 45%,rgba(0,0,0,.4) 50%,rgba(0,0,0,.28) 55%,transparent);pointer-events:none;opacity:0;transition:opacity .4s;z-index:999}
.ppbook.is-open::after{opacity:1}
.ppshadow{position:absolute;left:50%;right:0;top:0;bottom:0;border-radius:4px 12px 12px 4px;box-shadow:0 30px 60px -18px rgba(0,0,0,.75),0 0 0 1px rgba(255,255,255,.04);transition:left .7s,right .7s,border-radius .7s;pointer-events:none}
.ppbook.is-open .ppshadow{left:0;border-radius:12px}
.ppbook.is-end .ppshadow{left:0;right:50%;border-radius:12px 4px 4px 12px}
.leaf{position:absolute;top:0;left:50%;width:50%;height:100%;transform-origin:left center;transform-style:preserve-3d;transition:transform 1s cubic-bezier(.645,.045,.355,1)}
.leaf.flipped{transform:rotateY(-180deg)}
.face{position:absolute;inset:0;backface-visibility:hidden;-webkit-backface-visibility:hidden;overflow:hidden;background:#f6f1e4}
.face img{width:100%;height:100%;display:block;object-fit:fill}
.face.front{border-radius:0 10px 10px 0}
.face.back{transform:rotateY(180deg);border-radius:10px 0 0 10px}
.face::after{content:"";position:absolute;inset:0;pointer-events:none}
.face.front::after{background:linear-gradient(90deg,rgba(0,0,0,.22),rgba(0,0,0,.06) 6%,transparent 14%,transparent 92%,rgba(255,255,255,.08))}
.face.back::after{background:linear-gradient(270deg,rgba(0,0,0,.22),rgba(0,0,0,.06) 6%,transparent 14%)}
.leaf.turning .face::before{content:"";position:absolute;inset:0;z-index:2;pointer-events:none;background:linear-gradient(90deg,rgba(0,0,0,.35),rgba(255,255,255,.15));animation:turnshade 1s ease-in-out both}
.leaf:not(.flipped):hover .face.front .curl{opacity:1}
.curl{position:absolute;right:0;bottom:0;width:46px;height:46px;background:linear-gradient(315deg,transparent 48%,rgba(0,0,0,.12) 50%,#fff 52%,#e9e3d4 70%);border-radius:0 0 10px 0;opacity:0;transition:opacity .25s;z-index:3;pointer-events:none}
.ppload{position:absolute;inset:0;display:grid;place-content:center;justify-items:center;gap:12px;color:#c7d2e4;text-align:center}
.ppload .bar{width:220px;height:6px;border-radius:99px;background:rgba(255,255,255,.12);overflow:hidden;position:static;backdrop-filter:none}
.ppload .bar i{display:block;height:100%;width:0;background:linear-gradient(90deg,var(--lime),var(--green2));transition:width .2s}
.ppctl{display:flex;align-items:center;justify-content:center;gap:14px;margin-top:6px}
.ppctl button{width:46px;height:46px;border-radius:50%;border:0;cursor:pointer;background:rgba(255,255,255,.1);color:#fff;font-size:1.3rem;transition:background .2s,transform .2s}
.ppctl button:hover:not(:disabled){background:rgba(255,255,255,.22);transform:scale(1.06)}
.ppctl button:disabled{opacity:.3;cursor:default}
.ppctl span{min-width:170px;text-align:center;font-weight:600;letter-spacing:.02em}
.ppdots{display:flex;gap:6px;justify-content:center;margin-top:12px;flex-wrap:wrap}
.ppdots button{width:8px;height:8px;border-radius:99px;border:0;padding:0;background:rgba(255,255,255,.25);cursor:pointer;transition:all .25s}
.ppdots button.is-on{width:24px;background:var(--lime)}
.pphint{text-align:center;color:#8d9bb5;font-size:.82rem;margin:10px 0 0}
.ppstage:fullscreen .ppctl{margin-top:18px}

/* horizontal passport book (cover with logo + crisp full-width landscape pages) */
.ppstage--horiz{padding:22px 0 14px}
.ppstage--horiz .ppctl{margin-top:18px}
.ppstage--horiz .ppctl span{min-width:210px}
.ppbook--horiz{position:relative;flex:none;perspective:2200px;container-type:inline-size;cursor:pointer}
.ppbook--horiz::after{display:none}
.hpage{position:absolute;inset:0;border-radius:14px;overflow:hidden;background:#f8f6f0;box-shadow:0 26px 56px -16px rgba(0,0,0,.78),0 0 0 1px rgba(255,255,255,.1);backface-visibility:hidden;transition:transform .6s cubic-bezier(.4,.08,.2,1),opacity .42s ease}
.hpage.is-active{transform:translateX(0) rotateY(0deg) scale(1);opacity:1;z-index:3}
.hpage.is-prev{transform:translateX(-16%) rotateY(-22deg) scale(.93);opacity:0;pointer-events:none;z-index:1}
.hpage.is-next{transform:translateX(16%) rotateY(22deg) scale(.93);opacity:0;pointer-events:none;z-index:2}
.hpage img{width:100%;height:100%;display:block;object-fit:contain;background:#f8f6f0}
.hpage:not(.is-last):hover .curl{opacity:1}
.hpage.ppcover-slide{background:transparent;box-shadow:none;display:flex;align-items:center;justify-content:center;overflow:visible}
.ppcover-card{position:relative;height:100%;max-width:100%;aspect-ratio:500/715;border-radius:6px 14px 14px 6px;overflow:hidden;background:#131c27;box-shadow:0 26px 56px -14px rgba(0,0,0,.88),inset 3px 0 0 rgba(255,255,255,.12),0 0 0 1px rgba(255,255,255,.1)}
.ppcover-card::before{content:"";position:absolute;left:0;top:0;bottom:0;width:12px;background:linear-gradient(90deg,rgba(255,255,255,.12),rgba(0,0,0,.4) 55%,transparent);pointer-events:none;z-index:2}
.ppcover-card img{width:100%;height:100%;object-fit:cover;display:block;background:#131c27}
.ppcover-open{position:absolute;right:8px;bottom:8px;z-index:4;display:inline-flex;align-items:center;gap:5px;padding:6px 13px;border-radius:99px;background:rgba(237,209,121,.16);border:1px solid rgba(237,209,121,.36);color:#f6e3a1;font-size:.82rem;font-weight:600;backdrop-filter:blur(6px);transition:background .2s,transform .2s}
.ppcover-slide:hover .ppcover-open{background:rgba(237,209,121,.26);transform:translateX(2px)}

.notfound{text-align:center;padding:90px 0}

@keyframes rise{from{opacity:0;transform:translateY(22px)}to{opacity:1;transform:none}}
@keyframes float{0%,100%{transform:translateY(0)}50%{transform:translateY(-12px)}}
@keyframes fade{from{opacity:0}}
@keyframes pop{from{opacity:0;transform:scale(.96) translateY(10px)}}
@keyframes vpulse{0%{box-shadow:0 0 0 0 rgba(255,255,255,.55)}70%{box-shadow:0 0 0 18px rgba(255,255,255,0)}100%{box-shadow:0 0 0 0 rgba(255,255,255,0)}}
@keyframes turnshade{0%{opacity:0}50%{opacity:1}100%{opacity:0}}

@media (max-width:980px){.layout{grid-template-columns:1fr}.side{position:static}.tiles{grid-template-columns:repeat(2,1fr)}.hero .wrap{grid-template-columns:1fr}.faces{display:none}}
@media (max-width:760px){
  .phead{grid-template-columns:1fr;text-align:center;padding:22px}.phead .ph{margin:-90px auto 0}.contact{justify-content:center}
  .pager{grid-template-columns:1fr}.bar .brand span{display:none}.bar .brand{font-size:.92rem}.bar .crumb a{padding:6px 12px}
  .stats{grid-template-columns:repeat(3,1fr);gap:10px}.stat{padding:12px 14px}.hero{padding:44px 0 110px}
  .cbcat .nums{margin-left:0}.edu li{grid-template-columns:40px 1fr}.edu .score{grid-column:2;justify-self:start}
  .tiles{grid-template-columns:1fr 1fr;gap:12px}.tile{padding:14px;gap:10px}.tile .ti{width:38px;height:38px}
  .viewer{padding:10px}.vbar .who small{display:none}
  .passport{padding:20px 14px 18px}.passport .pphead .acts{margin-left:0;width:100%}.passport .pphead .acts .btn{flex:1;justify-content:center;padding:10px 12px}
  .ppctl span{min-width:120px;font-size:.9rem}.ppstage{padding:18px 0 12px;min-height:240px}
}
@media (prefers-reduced-motion:reduce){*,*::before,*::after{animation:none!important;transition:none!important}html{scroll-behavior:auto}}
</style>
</head>
<body>
<header class="bar"><div class="wrap">
  <img src="assets/images/cbc-logo-mark.png" alt="">
  <span class="brand">Career Buddy College<b>+</b> <span>· Student profiles</span></span>
  <?php if ($param !== ''): ?><nav class="crumb"><a href="student-profile.php">← All students</a></nav><?php endif; ?>
</div></header>

<?php
$icDown = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/></svg>';
$icEye  = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>';

/* ======================================= LIST ======================================= */
if (!$student && $param === ''):
    $palette = [['#249038', '#57c785'], ['#2c5cc5', '#7aa2ff'], ['#d08700', '#f5c542'], ['#c93b3b', '#f08a8a'], ['#6d4bc7', '#a98bff'], ['#0e8a8a', '#5fd0c8']];
    $float = [['8%', '6%', '120px', '0s'], ['46%', '0%', '96px', '1.2s'], ['70%', '30%', '110px', '.6s'], ['24%', '48%', '100px', '1.8s'], ['56%', '60%', '84px', '2.4s'], ['0%', '62%', '76px', '3s']];
?>
<section class="hero"><div class="wrap">
  <div>
    <span class="eyebrow">✦ CBCAT qualified · Class of 2026</span>
    <h1 class="serif">Meet our <em>future</em><br>healthcare heroes</h1>
    <p class="lead">Physiotherapy and nursing students who made it through one of the most selective entrance tests — only <?= h(CBCAT_RATE) ?> of <?= (int) CBCAT_CANDIDATES ?> candidates qualified. Pick a student to see their full profile and CV.</p>
    <div class="stats">
      <div class="stat"><b data-count="<?= count($STUDENTS) ?>"><?= count($STUDENTS) ?></b><span>Students</span></div>
      <div class="stat"><b data-count="<?= count($programs) ?>"><?= count($programs) ?></b><span>Programmes</span></div>
      <div class="stat"><b data-count="<?= $certTotal ?>"><?= $certTotal ?></b><span>Certificates</span></div>
    </div>
  </div>
  <div class="faces" aria-hidden="true">
    <?php foreach (array_slice($STUDENTS, 0, count($float)) as $i => $s): [$x, $y, $sz, $d] = $float[$i]; ?>
      <img src="<?= h(photo_url($s)) ?>" alt="" style="--x:<?= $x ?>;--y:<?= $y ?>;--s:<?= $sz ?>;--d:<?= $d ?>">
    <?php endforeach; ?>
  </div>
</div></section>

<main class="wrap">
  <div class="toolbar">
    <label class="search"><span aria-hidden="true">🔍</span><input type="search" id="q" placeholder="Search by name, skill, city…" aria-label="Search students"></label>
    <div class="chips" role="group" aria-label="Filter by programme">
      <button class="chip is-on" data-f="">All</button>
      <?php foreach ($programs as $pg): ?><button class="chip" data-f="<?= h($pg) ?>"><?= h($programName[$pg] ?? $pg) ?></button><?php endforeach; ?>
    </div>
  </div>

  <div class="grid" id="grid">
  <?php foreach ($STUDENTS as $i => $s): $c = $palette[$i % count($palette)]; $c12 = class12($s); ?>
    <a class="scard" href="<?= h(profile_url($s)) ?>" style="--i:<?= $i ?>;--c1:<?= $c[0] ?>;--c2:<?= $c[1] ?>"
       data-program="<?= h($s['program']) ?>" data-text="<?= h(strtolower($s['name'] . ' ' . $s['program'] . ' ' . $s['headline'] . ' ' . $s['location'] . ' ' . implode(' ', $s['skills']))) ?>">
      <div class="cover"></div>
      <span class="pill">CBCAT qualified</span>
      <div class="ph"><img src="<?= h(photo_url($s)) ?>" alt="Photo of <?= h($s['name']) ?>" loading="lazy"></div>
      <div class="body">
        <h3 class="serif"><?= h($s['name']) ?></h3>
        <span class="prog"><?= h($s['headline']) ?></span>
        <div class="tags"><?php foreach (array_slice($s['skills'], 0, 3) as $sk): ?><span><?= h($sk) ?></span><?php endforeach; ?></div>
        <div class="facts">
          <div><b><?= $c12 ? h($c12) : '—' ?></b>Class 12</div>
          <div><b><?= count($s['certifications']) ?></b>Certificates</div>
        </div>
        <div class="cta"><span>View profile</span><i>→</i></div>
      </div>
    </a>
  <?php endforeach; ?>
  </div>
  <p class="noresults" id="none">No students match your search.</p>
</main>

<?php
/* ===================================== NOT FOUND ===================================== */
elseif (!$student): ?>
<main class="wrap notfound">
  <div style="font-size:3.4rem">🔎</div>
  <h1 class="serif">We couldn’t find that student</h1>
  <p style="color:var(--muted)">The link may be old or mistyped.</p>
  <a class="btn btn--green" href="student-profile.php">See all students →</a>
</main>

<?php
/* ====================================== PROFILE ====================================== */
else:
    $s = $student;
    $hasCv = SHOW_CV && cv_path($s) !== null;
    $hasPassport = passport_path($s) !== null;
    $video = video_of($s);
    $first = explode(' ', $s['name'])[0];
    $c12 = class12($s);
    $phone = preg_replace('/[^\d+]/', '', (string) $s['phone']);
    if ($phone !== '' && $phone[0] !== '+' && strlen($phone) === 10) $phone = '+91' . $phone;
    $n = count($STUDENTS);
    $prev = $STUDENTS[($s['_index'] - 1 + $n) % $n];
    $next = $STUDENTS[($s['_index'] + 1) % $n];
    $eduIcons = ['🎓', '🏫', '📘'];
?>
<div class="pcover"></div>
<main class="wrap">
  <section class="phead">
    <div class="ph"><img src="<?= h(photo_url($s)) ?>" alt="Photo of <?= h($s['name']) ?>"></div>
    <div>
      <h1 class="serif"><?= h($s['name']) ?></h1>
      <p class="sub"><?= h($s['headline']) ?></p>
      <div class="contact">
        <span title="Use “Need details” to get the full number">📞 <?= $phone ? h(mask_phone((string) $s['phone'])) : 'Shared on request' ?></span>
        <span title="Use “Need details” to get the full email">✉️ <?= $s['email'] ? h(mask_email((string) $s['email'])) : 'Shared on request' ?></span>
        <?php if ($s['location']): ?><span>📍 <?= h($s['location']) ?></span><?php endif; ?>
        <?php if (!empty($s['linkedin'])): ?><a href="<?= h($s['linkedin']) ?>" target="_blank" rel="noopener noreferrer">💼 LinkedIn</a><?php endif; ?>
      </div>
    </div>
    <div class="pside">
      <button class="btn btn--green" type="button" data-open-rq>📩 Need details</button>
      <?php if ($hasCv): ?>
      <button class="btn btn--ghost" type="button" data-open-cv><?= $icEye ?> View CV</button>
      <?php endif; ?>
    </div>
  </section>

  <div class="tiles">
    <div class="tile" style="--i:0;--tbg:var(--green-soft)"><div class="ti">🎓</div><div><span>Programme</span><b><?= h($s['program']) ?></b></div></div>
    <div class="tile" style="--i:1;--tbg:var(--amber-soft)"><div class="ti">📊</div><div><span>Class 12</span><b><?= $c12 ? h($c12) : '—' ?></b></div></div>
    <div class="tile" style="--i:2;--tbg:var(--blue-soft)"><div class="ti">🏅</div><div><span>Certificates</span><b><?= count($s['certifications']) ?></b></div></div>
    <div class="tile" style="--i:3;--tbg:var(--violet-soft)"><div class="ti">💡</div><div><span>Skills</span><b><?= count($s['skills']) ?></b></div></div>
  </div>

  <section class="cbcat">
    <div class="medal">🏆</div>
    <div><h2 class="serif">CBCAT — Qualified</h2><p>Cleared a highly competitive entrance selection</p></div>
    <div class="nums"><div><b><?= h(CBCAT_RATE) ?></b><small>Selection rate</small></div><div><b><?= (int) CBCAT_CANDIDATES ?></b><small>Candidates</small></div></div>
  </section>

  <div class="layout">
    <div>
      <section class="card"><h2><span class="ic">👋</span>About <?= h(explode(' ', $s['name'])[0]) ?></h2>
        <p class="summary"><?= h($s['summary']) ?></p>
        <?php if (!empty($s['focus'])): ?><p class="focus">🎯 Programme focus: <?= h($s['focus']) ?></p><?php endif; ?>
      </section>

      <?php if (SHOW_VIDEO): /* video section switched off for now — set SHOW_VIDEO to true at the top to bring it back */ ?>
      <section class="card" id="video"><h2><span class="ic">🎬</span>Meet <?= h($first) ?> on video<?php if ($video['demo']): ?><span class="tagdemo" title="A sample clip is shown until this student's own video is added">Demo video</span><?php endif; ?></h2>
        <div class="vwrap">
          <?php if ($video['type'] === 'youtube'): ?>
            <iframe src="<?= h($video['src']) ?>" title="<?= h($s['name']) ?> — video" loading="lazy" allow="accelerometer; autoplay; encrypted-media; gyroscope; picture-in-picture; fullscreen" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"></iframe>
          <?php else: ?>
            <video id="svideo" src="<?= h($video['src'] . (str_contains($video['src'], '#') ? '' : '#t=0.5')) ?>" preload="metadata" playsinline controls controlslist="nodownload"></video>
            <button class="vplay" type="button" id="vplay" aria-label="Play video"><span></span><em>▶ Watch <?= h($first) ?>’s introduction</em></button>
          <?php endif; ?>
        </div>
      </section>
      <?php endif; ?>

      <?php if ($hasPassport): $ppMode = ($s['passport_mode'] ?? 'horizontal') === 'book' ? 'book' : 'horizontal'; $ppSpec = passport_spec($s); ?>
      <section class="card passport" id="passport">
        <div class="pphead">
          <h2 class="serif"><span class="ic">🛂</span>Global Passport</h2>
          <div class="acts">
            <button class="btn btn--ghost" type="button" id="ppfull">⛶ Full screen</button>
            <a class="btn btn--white" href="<?= h(passport_url($s, true)) ?>" download><?= $icDown ?> Download</a>
          </div>
          <p>Click the passport, swipe, or use the ← → keys to turn the pages.</p>
        </div>
        <div class="ppstage<?= $ppMode === 'horizontal' ? ' ppstage--horiz' : '' ?>" id="ppstage" data-src="<?= h(passport_url($s)) ?>" data-mode="<?= h($ppMode) ?>" data-spec="<?= h(json_encode($ppSpec ?: (object) [], JSON_UNESCAPED_SLASHES)) ?>">
          <div class="ppload" id="ppload"><div style="font-size:2rem">📖</div><span id="pptext">Opening the passport…</span><div class="bar"><i id="ppbar"></i></div></div>
          <div class="ppbook<?= $ppMode === 'horizontal' ? ' ppbook--horiz' : '' ?>" id="ppbook" role="region" aria-label="Passport pages" tabindex="0"><?= $ppMode === 'book' ? '<div class="ppshadow"></div>' : '' ?></div>
          <div class="ppctl" id="ppctl" hidden>
            <button type="button" id="ppprev" aria-label="Previous page">‹</button>
            <span id="pplabel" aria-live="polite">Cover</span>
            <button type="button" id="ppnext" aria-label="Next page">›</button>
          </div>
          <div class="ppdots" id="ppdots"></div>
        </div>
        <p class="pphint" id="pphint" hidden>Tip: turn your phone sideways for a bigger passport.</p>
      </section>
      <?php else: ?>
      <section class="card passport" id="passport">
        <div class="pphead"><h2 class="serif"><span class="ic">🛂</span>Global Passport</h2></div>
        <div class="ppsoon"><div style="font-size:2.2rem">📘</div><b>Passport coming soon</b><span><?= h(explode(' ', $s['name'])[0]) ?>’s Global Passport will be updated by 20 December.</span></div>
      </section>
      <?php endif; ?>

      <?php if ($s['education']): ?>
      <section class="card"><h2><span class="ic">📚</span>Education</h2>
        <ul class="edu">
          <?php foreach ($s['education'] as $i => [$what, $where, $when, $score]): ?>
            <li><span class="dot"><?= $eduIcons[min($i, 2)] ?></span>
              <div><?php if ($when !== ''): ?><span class="yr"><?= h($when) ?></span><?php endif; ?><b><?= h($what) ?></b><?php if ($where !== ''): ?><small><?= h($where) ?></small><?php endif; ?></div>
              <?php if ($score !== ''): ?><span class="score"><?= h($score) ?></span><?php endif; ?></li>
          <?php endforeach; ?>
        </ul>
      </section>
      <?php endif; ?>

      <?php if ($s['achievements']): ?>
      <section class="card"><h2><span class="ic">⭐</span>Achievements &amp; leadership</h2>
        <div class="ach">
          <?php foreach ($s['achievements'] as [$t, $pts]): ?>
            <div><b><?= h($t) ?></b><?php if ($pts): ?><ul><?php foreach ($pts as $pt): ?><li><?= h($pt) ?></li><?php endforeach; ?></ul><?php endif; ?></div>
          <?php endforeach; ?>
        </div>
      </section>
      <?php endif; ?>

      <?php if ($s['certifications']): ?>
      <section class="card"><h2><span class="ic">🏅</span>Certifications</h2>
        <div class="certs">
          <?php foreach ($s['certifications'] as [$t, $d]): ?>
            <div class="cert"><span class="ci">📜</span><div><b><?= h($t) ?></b><?php if ($d !== ''): ?><small><?= h($d) ?></small><?php endif; ?></div></div>
          <?php endforeach; ?>
        </div>
      </section>
      <?php endif; ?>

      <?php if ($s['activities']): ?>
      <section class="card"><h2><span class="ic">🎨</span>Activities &amp; hobbies</h2>
        <ul class="list"><?php foreach ($s['activities'] as $a): ?><li><?= h($a) ?></li><?php endforeach; ?></ul>
      </section>
      <?php endif; ?>

      <?php if ($s['personal']): ?>
      <section class="card"><h2><span class="ic">👤</span>Personal information</h2>
        <dl class="kv"><?php foreach ($s['personal'] as $k => $v): ?><div><dt><?= h($k) ?></dt><dd><?= h($v) ?></dd></div><?php endforeach; ?></dl>
      </section>
      <?php endif; ?>
    </div>

    <aside class="side">
      <section class="card rqcard">
        <h2><span class="ic">🔒</span>Full CV &amp; contact details</h2>
        <p><?= h($first) ?>’s CV, phone number and email are shared on request. Tell us a little about yourself and we will get back to you.</p>
        <button class="btn btn--green" type="button" data-open-rq>📩 Need details</button>
      </section>

      <?php if ($hasCv): ?>
      <section class="card cvcard">
        <button class="cvthumb" type="button" data-open-cv aria-label="Open <?= h($s['name']) ?>'s CV">
          <iframe src="<?= h(cv_url($s)) ?>#toolbar=0&amp;navpanes=0&amp;view=FitH" title="CV preview" tabindex="-1" loading="lazy"></iframe>
          <span class="ov"><span>🔍 Click to open full CV</span></span>
        </button>
        <div class="cvbody">
          <h2><span class="ic">📄</span>Curriculum vitae</h2>
          <p><?= h($s['name']) ?>’s CV as a PDF.</p>
          <div class="btns">
            <button class="btn btn--green" type="button" data-open-cv><?= $icEye ?> View CV</button>
            <a class="btn btn--ghost" href="<?= h(cv_url($s, true)) ?>" download><?= $icDown ?> Download PDF</a>
          </div>
        </div>
      </section>
      <?php endif; ?>

      <?php if ($s['skills']): ?>
      <section class="card"><h2><span class="ic">💡</span>Skills</h2><div class="tagcloud"><?php foreach ($s['skills'] as $x): ?><span><?= h($x) ?></span><?php endforeach; ?></div></section>
      <?php endif; ?>
      <?php if ($s['languages']): ?>
      <section class="card"><h2><span class="ic">🗣️</span>Languages</h2><div class="tagcloud lang"><?php foreach ($s['languages'] as $x): ?><span><?= h($x) ?></span><?php endforeach; ?></div></section>
      <?php endif; ?>
      <?php if ($s['interests']): ?>
      <section class="card"><h2><span class="ic">🧭</span>Areas of interest</h2><div class="tagcloud int"><?php foreach ($s['interests'] as $x): ?><span><?= h($x) ?></span><?php endforeach; ?></div></section>
      <?php endif; ?>
    </aside>
  </div>


  <?php if ($n > 1): ?>
  <nav class="pager">
    <a href="<?= h(profile_url($prev)) ?>"><img src="<?= h(photo_url($prev)) ?>" alt=""><span><small>← Previous</small><b><?= h($prev['name']) ?></b></span></a>
    <a class="next" href="<?= h(profile_url($next)) ?>"><span><small>Next →</small><b><?= h($next['name']) ?></b></span><img src="<?= h(photo_url($next)) ?>" alt=""></a>
  </nav>
  <?php endif; ?>
</main>

<div class="rqmodal" id="rqmodal" role="dialog" aria-modal="true" aria-labelledby="rqtitle" hidden>
  <div class="rqbox">
    <button class="rqx" type="button" data-close-rq aria-label="Close">×</button>
    <div class="rqhead">
      <img src="<?= h(photo_url($s)) ?>" alt="">
      <div><h2 id="rqtitle" class="serif">Request <?= h($first) ?>’s details</h2><p>CV, phone number and email of <?= h($s['name']) ?></p></div>
    </div>
    <form id="rqform" action="<?= h('student-profile.php?enquire=' . rawurlencode(key_of($s))) ?>" method="post" novalidate>
      <input type="hidden" name="csrf" value="<?= h($_SESSION['sp_csrf']) ?>">
      <div class="hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
      <label class="fld"><span>Your name</span><input name="name" type="text" maxlength="80" autocomplete="name" required><em data-err="name"></em></label>
      <label class="fld"><span>Mobile number</span><input name="mobile" type="tel" inputmode="numeric" maxlength="14" autocomplete="tel-national" placeholder="10-digit mobile" required><em data-err="mobile"></em></label>
      <label class="fld"><span>Email</span><input name="email" type="email" maxlength="120" autocomplete="email" required><em data-err="email"></em></label>
      <label class="fld"><span>Reason for the details</span><textarea name="reason" rows="3" maxlength="1000" placeholder="e.g. We are hiring physiotherapy interns and would like to contact <?= h($first) ?>." required></textarea><em data-err="reason"></em></label>
      <p class="rqmsg" id="rqmsg" role="alert"></p>
      <button class="btn btn--green rqsend" type="submit">Send request</button>
    </form>
    <div class="rqdone" id="rqdone" hidden>
      <div style="font-size:2.4rem">✅</div>
      <h3 class="serif">Request sent</h3>
      <p>Thank you! Our team will review your request and get back to you soon.</p>
      <button class="btn btn--ghost" type="button" data-close-rq>Close</button>
    </div>
  </div>
</div>

<?php if ($hasCv): ?>
<div class="viewer" id="viewer" role="dialog" aria-modal="true" aria-label="<?= h($s['name']) ?>'s CV">
  <div class="vbar">
    <img src="<?= h(photo_url($s)) ?>" alt="">
    <div class="who"><b><?= h($s['name']) ?> — CV</b><small><?= h($s['headline']) ?></small></div>
    <span class="sp"></span>
    <a class="btn btn--white" href="<?= h(cv_url($s, true)) ?>" download><?= $icDown ?> Download</a>
    <button class="x" type="button" data-close-cv aria-label="Close">×</button>
  </div>
  <div class="vframe">
    <iframe id="cvframe" title="<?= h($s['name']) ?>'s CV" data-src="<?= h(cv_url($s)) ?>#view=FitH"></iframe>
    <div class="vfallback" id="cvfallback">
      <p style="font-size:2.4rem;margin:0">📄</p>
      <p>Your browser can’t show the PDF here.</p>
      <p><a class="btn btn--green" href="<?= h(cv_url($s)) ?>" target="_blank" rel="noopener"><?= $icEye ?> Open CV</a>
         <a class="btn btn--ghost" href="<?= h(cv_url($s, true)) ?>" download><?= $icDown ?> Download PDF</a></p>
    </div>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>

<script>
// list: live search + programme chips + count-up numbers
(function () {
  var grid = document.getElementById('grid'); if (!grid) return;
  var q = document.getElementById('q'), none = document.getElementById('none'), f = '';
  function apply() {
    var t = q.value.trim().toLowerCase(), shown = 0;
    grid.querySelectorAll('.scard').forEach(function (c) {
      var ok = (!f || c.dataset.program === f) && (!t || c.dataset.text.indexOf(t) !== -1);
      c.style.display = ok ? '' : 'none'; if (ok) shown++;
    });
    none.style.display = shown ? 'none' : 'block';
  }
  q.addEventListener('input', apply);
  document.querySelectorAll('.chip').forEach(function (b) {
    b.addEventListener('click', function () {
      document.querySelectorAll('.chip').forEach(function (x) { x.classList.remove('is-on'); });
      b.classList.add('is-on'); f = b.dataset.f; apply();
    });
  });
  document.querySelectorAll('[data-count]').forEach(function (el) {
    var end = +el.dataset.count, n = 0, step = Math.max(1, Math.ceil(end / 20));
    el.textContent = '0';
    var t = setInterval(function () { n = Math.min(end, n + step); el.textContent = n; if (n >= end) clearInterval(t); }, 40);
  });
})();
// profile: full-screen CV viewer (Esc or × closes it)
(function () {
  var v = document.getElementById('viewer'); if (!v) return;
  var fr = document.getElementById('cvframe'), fb = document.getElementById('cvfallback');
  // phones and tablets usually cannot show a PDF inside a page: offer open / download instead
  var noInline = /Android|iPhone|iPad|iPod/i.test(navigator.userAgent) || navigator.pdfViewerEnabled === false;
  if (noInline) document.querySelectorAll('.cvthumb').forEach(function (t) { t.style.display = 'none'; });
  function open() {
    if (noInline) { fr.style.display = 'none'; fb.style.display = 'block'; }
    else if (!fr.src) fr.src = fr.dataset.src;
    v.classList.add('is-open'); document.body.classList.add('noscroll');
    v.querySelector('[data-close-cv]').focus();
    if (location.hash !== '#cv') history.replaceState(null, '', '#cv');
  }
  function close() {
    v.classList.remove('is-open'); document.body.classList.remove('noscroll');
    if (location.hash === '#cv') history.replaceState(null, '', location.pathname + location.search);
  }
  document.querySelectorAll('[data-open-cv]').forEach(function (b) { b.addEventListener('click', open); });
  v.querySelector('[data-close-cv]').addEventListener('click', close);
  v.addEventListener('click', function (e) { if (e.target === v) close(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && v.classList.contains('is-open')) close(); });
  if (location.hash === '#cv') open();
})();
// profile: "Need details" pop-up form
(function () {
  var m = document.getElementById('rqmodal'); if (!m) return;
  var form = document.getElementById('rqform'), msg = document.getElementById('rqmsg'), done = document.getElementById('rqdone');
  var send = form.querySelector('.rqsend'), last = null;
  function open(e) {
    last = e && e.currentTarget; m.hidden = false; document.body.classList.add('noscroll');
    setTimeout(function () { (done.hidden ? form.querySelector('input[name=name]') : done.querySelector('button')).focus(); }, 30);
  }
  function close() { m.hidden = true; document.body.classList.remove('noscroll'); if (last) last.focus(); }
  document.querySelectorAll('[data-open-rq]').forEach(function (b) { b.addEventListener('click', open); });
  m.querySelectorAll('[data-close-rq]').forEach(function (b) { b.addEventListener('click', close); });
  m.addEventListener('click', function (e) { if (e.target === m) close(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !m.hidden) close(); });
  function showErrors(f) {
    form.querySelectorAll('[data-err]').forEach(function (el) {
      var t = (f && f[el.dataset.err]) || ''; el.textContent = t;
      el.parentNode.classList.toggle('bad', !!t);
    });
  }
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var d = new FormData(form), f = {};
    if (d.get('name').trim().length < 2) f.name = 'Please enter your name.';
    var mob = d.get('mobile').replace(/\D/g, '').replace(/^91(?=\d{10}$)/, '');
    if (!/^[6-9]\d{9}$/.test(mob)) f.mobile = 'Please enter a valid 10-digit mobile number.';
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(d.get('email').trim())) f.email = 'Please enter a valid email address.';
    if (d.get('reason').trim().length < 5) f.reason = 'Please tell us why you need the details.';
    showErrors(f); msg.textContent = '';
    if (Object.keys(f).length) { form.querySelector('.bad input, .bad textarea').focus(); return; }
    send.disabled = true; send.textContent = 'Sending…';
    fetch(form.action, { method: 'POST', body: d, credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
      .then(function (j) {
        if (j.ok) { form.hidden = true; done.hidden = false; done.querySelector('button').focus(); return; }
        showErrors(j.fields); msg.textContent = j.error || 'Sorry, something went wrong. Please try again.';
      })
      .catch(function () { msg.textContent = 'Could not connect. Please check your internet and try again.'; })
      .finally(function () { send.disabled = false; send.textContent = 'Send request'; });
  });
})();
// profile: big play button over the video
(function () {
  var vd = document.getElementById('svideo'), pb = document.getElementById('vplay'); if (!vd || !pb) return;
  var wrap = vd.parentNode;
  pb.addEventListener('click', function () { vd.play(); });
  vd.addEventListener('play', function () { wrap.classList.add('is-playing'); });
  vd.addEventListener('pause', function () { if (vd.currentTime === 0 || vd.ended) wrap.classList.remove('is-playing'); });
  vd.addEventListener('ended', function () { wrap.classList.remove('is-playing'); });
})();
</script>
<?php if ($student && passport_path($student)): ?>
<script type="module">
/*
 * Passport book. PDF.js draws every page of the PDF into an image; each pair of pages becomes one "leaf"
 * (front = right-hand page, back = the next left-hand page) that turns around the spine in 3D.
 * When data-mode="horizontal", starts with an embossed Passport Front Cover + crisp horizontal cropped pages.
 */
const stage = document.getElementById('ppstage');
const book = document.getElementById('ppbook');
const load = document.getElementById('ppload'), bar = document.getElementById('ppbar'), txt = document.getElementById('pptext');
const ctl = document.getElementById('ppctl'), label = document.getElementById('pplabel');
const prevB = document.getElementById('ppprev'), nextB = document.getElementById('ppnext'), dots = document.getElementById('ppdots');
const PDFJS = 'https://cdn.jsdelivr.net/npm/pdfjs-dist@4.10.38/';
const mode = stage.dataset.mode || 'horizontal';
let spec = {};
try { spec = JSON.parse(stage.dataset.spec || '{}') || {}; } catch (_) { spec = {}; }

let leaves = [], hpages = [], cur = 0, total = 0, ratio = mode === 'horizontal' ? 1.42 : 0.78;

function fail(msg) {
  txt.innerHTML = msg + '<br><a class="btn btn--white" style="margin-top:12px" href="' + stage.dataset.src + '" target="_blank" rel="noopener">Open the passport PDF</a>';
  bar.parentNode.style.display = 'none';
}

function processHorizontalPage(srcCanvas, pageNum) {
  const pSpec = (spec.pages && (spec.pages[pageNum] || spec.pages[String(pageNum)])) || {};
  let work = srcCanvas;
  if (pSpec.rot === -90 || pSpec.rot === 90 || pSpec.rot === 180) {
    const rc = document.createElement('canvas');
    if (pSpec.rot === 180) {
      rc.width = srcCanvas.width; rc.height = srcCanvas.height;
      const ctx = rc.getContext('2d');
      ctx.translate(rc.width, rc.height); ctx.rotate(Math.PI); ctx.drawImage(srcCanvas, 0, 0);
    } else {
      rc.width = srcCanvas.height; rc.height = srcCanvas.width;
      const ctx = rc.getContext('2d');
      if (pSpec.rot === -90) { ctx.translate(0, rc.height); ctx.rotate(-Math.PI / 2); }
      else { ctx.translate(rc.width, 0); ctx.rotate(Math.PI / 2); }
      ctx.drawImage(srcCanvas, 0, 0);
    }
    work = rc;
  }
  const [x0, x1] = pSpec.x || [0, 1];
  const [y0, y1] = pSpec.y || [0, 1];
  const sx = Math.round(work.width * x0), sy = Math.round(work.height * y0);
  const sw = Math.max(1, Math.round(work.width * (x1 - x0)));
  const sh = Math.max(1, Math.round(work.height * (y1 - y0)));
  if (sx === 0 && sy === 0 && sw === work.width && sh === work.height) {
    return { src: work.toDataURL('image/png'), ratio: work.width / work.height };
  }
  const out = document.createElement('canvas');
  out.width = sw; out.height = sh;
  out.getContext('2d').drawImage(work, sx, sy, sw, sh, 0, 0, sw, sh);
  return { src: out.toDataURL('image/png'), ratio: sw / sh };
}

function makePassportCover(coverSrc) {
  const slide = document.createElement('div');
  slide.className = 'hpage ppcover-slide';
  slide.innerHTML =
    '<div class="ppcover-card">'
    + '<img src="' + (coverSrc || 'assets/images/passport-front-cover.jpg?v=1') + '" alt="Passport Front Cover">'
    + '<span class="curl"></span>'
    + '</div>'
    + '<span class="ppcover-open">Open passport →</span>';
  return slide;
}

let passportStarted = false;
async function startPassport() {
  if (passportStarted) return;
  passportStarted = true;
  try {
    const pdfjs = await import(PDFJS + 'build/pdf.min.mjs');
    pdfjs.GlobalWorkerOptions.workerSrc = PDFJS + 'build/pdf.worker.min.mjs';
    const doc = await pdfjs.getDocument({ url: stage.dataset.src, disableRange: true, disableStream: true,
      cMapUrl: PDFJS + 'cmaps/', cMapPacked: true, standardFontDataUrl: PDFJS + 'standard_fonts/' }).promise;
    total = doc.numPages;
    const imgs = [];
    let coverImg = null;
    for (let i = 1; i <= total; i++) {
      const page = await doc.getPage(i);
      const v1 = page.getViewport({ scale: 1 });
      const scale = mode === 'horizontal' ? Math.min(4.5, Math.max(2000 / Math.min(v1.width, v1.height), 1.4)) : 900 / v1.width;
      const vp = page.getViewport({ scale });
      const c = document.createElement('canvas'); c.width = Math.round(vp.width); c.height = Math.round(vp.height);
      await page.render({ canvasContext: c.getContext('2d'), viewport: vp }).promise;
      if (mode === 'horizontal') {
        if (spec.cover === 'pdf1' && i === 1) {
          coverImg = c.toDataURL('image/png');
        } else {
          const res = processHorizontalPage(c, i);
          if (imgs.length === 0) ratio = res.ratio;
          imgs.push(res.src);
        }
      } else {
        if (i === 1) ratio = v1.width / v1.height;
        imgs.push(c.toDataURL('image/jpeg', 0.9));
      }
      bar.style.width = Math.round(i / total * 100) + '%';
      txt.textContent = 'Opening the passport… page ' + i + ' of ' + total;
    }
    if (mode === 'horizontal') buildHoriz(imgs, coverImg);
    else build(imgs);
  } catch (e) {
    console.error(e);
    fail('The passport could not be shown here.');
  }
}

if ('IntersectionObserver' in window && location.hash !== '#passport') {
  const io = new IntersectionObserver((entries) => {
    if (entries[0].isIntersecting) { io.disconnect(); startPassport(); }
  }, { rootMargin: '500px 0px' });
  io.observe(stage);
} else {
  startPassport();
}

function buildHoriz(imgs, coverImg) {
  const cover = makePassportCover(coverImg);
  book.appendChild(cover); hpages.push(cover);
  imgs.forEach((src, idx) => {
    const slide = document.createElement('div');
    const isLast = idx === imgs.length - 1;
    slide.className = 'hpage' + (isLast ? ' is-last' : '');
    const pageName = idx === 0 ? 'Passport identity page' : (imgs.length === 2 && idx === 1) ? 'Passport parents and address page' : 'Passport page ' + (idx + 1);
    slide.innerHTML = '<img alt="' + pageName + '" src="' + src + '">' + (isLast ? '' : '<span class="curl"></span>');
    book.appendChild(slide); hpages.push(slide);
  });
  hpages.forEach((_, i) => {
    const d = document.createElement('button'); d.type = 'button';
    d.setAttribute('aria-label', i === 0 ? 'Passport Cover' : i === 1 ? 'Identity Page' : (imgs.length === 2 && i === 2) ? 'Parents & Address' : 'Page ' + i);
    d.addEventListener('click', () => go(i)); dots.appendChild(d);
  });
  load.remove(); ctl.hidden = false;
  size(); render(false);
  window.addEventListener('resize', size);
  document.addEventListener('fullscreenchange', size);
}

function build(imgs) {
  const n = Math.ceil(imgs.length / 2);
  for (let i = 0; i < n; i++) {
    const leaf = document.createElement('div'); leaf.className = 'leaf';
    const f = imgs[2 * i], b = imgs[2 * i + 1];
    leaf.innerHTML = '<div class="face front"><img alt="Passport page ' + (2 * i + 1) + '" src="' + f + '"><span class="curl"></span></div>'
                   + '<div class="face back">' + (b ? '<img alt="Passport page ' + (2 * i + 2) + '" src="' + b + '">' : '') + '</div>';
    book.appendChild(leaf); leaves.push(leaf);
  }
  for (let i = 0; i <= n; i++) {
    const d = document.createElement('button'); d.type = 'button';
    d.setAttribute('aria-label', i === 0 ? 'Cover' : i === n ? 'Back cover' : 'Pages ' + (2 * i) + '–' + (2 * i + 1));
    d.addEventListener('click', () => go(i)); dots.appendChild(d);
  }
  load.remove(); ctl.hidden = false;
  size(); render(false);
  window.addEventListener('resize', size);
  document.addEventListener('fullscreenchange', size);
}

/* fit single horizontal card or two vertical pages side by side in the stage (or the whole screen) */
function size() {
  const fs = document.fullscreenElement === stage;
  const sw = stage.clientWidth - (fs ? 40 : 0);
  if (mode === 'horizontal') {
    const maxH = fs ? window.innerHeight - 150 : Math.min(window.innerHeight * 0.72, 620);
    const w = Math.max(240, Math.min(sw, maxH * ratio));
    book.style.width = w + 'px'; book.style.height = (w / ratio) + 'px';
    document.getElementById('pphint').hidden = true;
    return;
  }
  const maxH = fs ? window.innerHeight - 150 : Math.min(window.innerHeight * 0.7, 700);
  const w = Math.max(120, Math.min(sw / 2 - 6, maxH * ratio));
  book.style.width = (2 * w) + 'px'; book.style.height = (w / ratio) + 'px';
  const portraitPhone = window.innerWidth < 600 && window.innerHeight > window.innerWidth;
  document.getElementById('pphint').hidden = !portraitPhone;
}

/* cur = active slide (horizontal) or how many leaves are turned (book) */
function render(animate = true, turning = -1) {
  if (mode === 'horizontal') {
    const max = hpages.length - 1;
    hpages.forEach((p, i) => {
      p.classList.toggle('is-active', i === cur);
      p.classList.toggle('is-prev', i < cur);
      p.classList.toggle('is-next', i > cur);
    });
    label.textContent = cur === 0 ? 'Passport Cover' : 'Page ' + cur + ' of ' + max + (cur === 1 ? ' · Identity' : (max === 2 && cur === 2) ? ' · Address' : '');
    prevB.disabled = cur === 0; nextB.disabled = cur === max;
    [...dots.children].forEach((d, i) => d.classList.toggle('is-on', i === cur));
    return;
  }
  const n = leaves.length;
  leaves.forEach((l, i) => {
    l.classList.toggle('flipped', i < cur);
    l.style.zIndex = i === turning ? n + 2 : (i < cur ? i + 1 : n - i);
  });
  book.classList.toggle('is-open', cur > 0 && cur < n);
  book.classList.toggle('is-end', cur === n);
  // closed book sits in the middle: shift by a quarter so the single cover is centred
  book.style.transform = cur === 0 ? 'translateX(-25%)' : cur === n ? 'translateX(25%)' : 'none';
  label.textContent = cur === 0 ? 'Cover' : cur === n ? 'Back cover' : 'Pages ' + (2 * cur) + '–' + Math.min(2 * cur + 1, total) + ' of ' + total;
  prevB.disabled = cur === 0; nextB.disabled = cur === n;
  [...dots.children].forEach((d, i) => d.classList.toggle('is-on', i === cur));
}

function turn(dir) {
  if (mode === 'horizontal') {
    const max = hpages.length - 1;
    if (dir > 0 && cur < max) { cur++; render(true); }
    else if (dir < 0 && cur > 0) { cur--; render(true); }
    return;
  }
  const n = leaves.length;
  if (dir > 0 && cur < n) { const i = cur; cur++; flip(i); }
  else if (dir < 0 && cur > 0) { cur--; flip(cur); }
}
function flip(i) {
  const l = leaves[i];
  l.classList.remove('turning'); void l.offsetWidth; l.classList.add('turning');
  render(true, i);
  clearTimeout(l._t);
  l._t = setTimeout(() => { l.classList.remove('turning'); render(false); }, 1000);
}
/* jump to a spread: turn the leaves one after another, like flicking through */
function go(target) {
  if (mode === 'horizontal') { cur = Math.max(0, Math.min(hpages.length - 1, target)); render(true); return; }
  const step = () => { if (cur === target) return; turn(target > cur ? 1 : -1); setTimeout(step, 120); };
  step();
}

prevB.addEventListener('click', () => turn(-1));
nextB.addEventListener('click', () => turn(1));
book.addEventListener('click', (e) => {
  if (Math.abs(e.clientX - downX) > 10) return;                 // that was a swipe
  const r = book.getBoundingClientRect();
  const mid = r.left + r.width / 2;
  const lastIdx = mode === 'horizontal' ? hpages.length - 1 : leaves.length;
  // closed: a click anywhere opens it; at the back: anywhere goes back
  if (cur === 0) return turn(1);
  if (cur === lastIdx) return turn(-1);
  turn(e.clientX < mid ? -1 : 1);
});
let downX = 0;
book.addEventListener('pointerdown', (e) => { downX = e.clientX; });
book.addEventListener('pointerup', (e) => { const dx = e.clientX - downX; if (Math.abs(dx) > 40) turn(dx < 0 ? 1 : -1); });
document.addEventListener('keydown', (e) => {
  if (!(leaves.length || hpages.length) || e.target.matches('input,textarea')) return;
  const r = stage.getBoundingClientRect();
  const visible = document.fullscreenElement === stage || (r.top < window.innerHeight * 0.7 && r.bottom > window.innerHeight * 0.3);
  if (!visible) return;
  if (e.key === 'ArrowRight') { turn(1); e.preventDefault(); }
  if (e.key === 'ArrowLeft') { turn(-1); e.preventDefault(); }
});
document.getElementById('ppfull').addEventListener('click', () => {
  if (document.fullscreenElement) document.exitFullscreen();
  else if (stage.requestFullscreen) stage.requestFullscreen();
  else stage.scrollIntoView({ behavior: 'smooth', block: 'center' });
});
</script>
<?php endif; ?>
</body>
</html>
