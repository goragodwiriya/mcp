# คู่มือมาตรฐาน .github/templates (ภาษาไทย)

เอกสารนี้อธิบายแบบละเอียดว่าไฟล์แต่ละตัวในชุด `.github` ใช้ทำอะไร, อะไรคือไฟล์ที่ใช้งานจริง, และต้องทำอะไรบ้างเมื่อเริ่มโปรเจ็กต์ใหม่

เหมาะสำหรับคนที่ยังไม่เคยตั้งค่า Copilot ในระดับรีโปมาก่อน

## 1) ภาพรวมที่ต้องเข้าใจก่อน

ในรีโปมาตรฐานนี้ เราแยกไฟล์เป็น 2 กลุ่มชัดเจน

1. ไฟล์ใช้งานจริง (Active)
	- ใช้โดย agent ตอนทำงานจริงในรีโปนี้
2. ไฟล์ต้นแบบ (Templates)
	- เก็บไว้สำหรับคัดลอกไปใช้ในรีโปใหม่

หลักการสำคัญคือ
- Active ต้องอยู่ในที่ที่ระบบโหลดจริง
- Template ต้องไม่ปะปนกับไฟล์ active จนทำให้ agent สับสน

## 2) โครงสร้างที่ใช้จริงในรีโปนี้

### 2.1 ไฟล์ Active (ใช้งานจริง)

1. [.github/copilot-instructions.md](../copilot-instructions.md)
	- เป็นไฟล์ index บอกว่ารีโปนี้ใช้ instruction ไหนบ้าง
	- บอกลำดับกฎว่าใช้ base ก่อน แล้วตามด้วยกฎเฉพาะรีโป

2. [.github/instructions/base-nowjs-kotchasan.instructions.md](../instructions/base-nowjs-kotchasan.instructions.md)
	- กฎฐานกลางของสแต็ก Now.js + Kotchasan + GCMS
	- ระบุ workflow ดึงความรู้จาก MCP, การแยกชั้น knowledge, และแนวทาง coding หลัก

3. [.github/instructions/repo-nowjs-booking.instructions.md](../instructions/repo-nowjs-booking.instructions.md)
	- กฎเฉพาะโปรเจ็กต์ตัวอย่าง (nowjs-booking)
	- บอกสถาปัตยกรรมจริง, entry points, คำสั่ง build/run/test/debug และข้อกำหนดเฉพาะรีโป

4. [AGENTS.md.template](AGENTS.md.template)
	- กฎ editor-agnostic สำหรับ Cursor, Copilot, Claude Code และ MCP client อื่น
	- สร้างอัตโนมัติด้วย `project_activate`

5. [.github/prompts/activate-project.prompt.md](../prompts/activate-project.prompt.md)
	- prompt สำหรับสั่ง agent ให้ activate/repair โครงสร้าง Copilot ของรีโป
	- ใช้เป็นจุดเริ่มต้นเมื่อเปิดโปรเจ็กต์หรือรีเฟรชการตั้งค่า

### 2.2 ไฟล์ Template (ไว้คัดลอกไปรีโปใหม่)

1. [.github/templates/instructions/project-kb-template.instructions.md](instructions/project-kb-template.instructions.md)
	- เทมเพลตแนวทางจัดการ knowledge/MCP ระดับโปรเจ็กต์

2. [.github/templates/instructions/repo-nowjs-template.instructions.md](instructions/repo-nowjs-template.instructions.md)
	- เทมเพลตกฎเฉพาะรีโปสำหรับตระกูล nowjs-*

3. [.github/templates/checklists/new-project-activate-checklist.md](checklists/new-project-activate-checklist.md)
	- เช็กลิสต์มาตรฐานสำหรับเริ่มรีโปใหม่ให้พร้อมใช้กับ Activate Project

## 3) กฎที่ "ถูกใช้จริง" ตอนนี้มีอะไรบ้าง

กฎด้านล่างคือกฎที่ active และมีผลกับการทำงานจริงของ agent ในรีโปนี้

### 3.1 กฎลำดับการใช้งาน instruction
- ใช้กฎจากไฟล์ base ก่อน
- แล้วค่อยทับด้วยกฎจากไฟล์ repo-specific
- ถ้าขัดกัน ให้กฎเฉพาะรีโปมีสิทธิ์สูงกว่า

อ้างอิง: [.github/copilot-instructions.md](../copilot-instructions.md)

### 3.2 กฎ docs-first และ source-of-truth
- ต้องอ่าน docs/knowledge ก่อนเดา
- พฤติกรรมสำคัญต้องยืนยันจาก source code จริง
- ถ้า docs ขัดกับโค้ด ให้เชื่อโค้ด และแก้ docs/knowledge ตาม
- ถ้าไม่แน่ใจหรือมีข้อขัดแย้ง หรือมีข้อเสนอแนะ ให้สอบถามก่อน ถึงจะลงมือแก้ไขจริง หากได้รับการอนุมัติ

อ้างอิง: [.github/instructions/base-nowjs-kotchasan.instructions.md](../instructions/base-nowjs-kotchasan.instructions.md)

### 3.3 กฎการใช้ MCP ความรู้ (personal-kb)
- เริ่ม session ด้วย `project_bootstrap` หรือ `handoff_get` ก่อนลงมือ
- จบงานที่ยังไม่เสร็จด้วย `handoff_save`; งานจบแล้วใช้ `handoff_clear`
- โปรเจ็กต์ใหม่: รัน `project_activate(repo_path=..., apply=true)` ครั้งเดียวเพื่อสร้าง `AGENTS.md` และ `.github/instructions/` อัตโนมัติ
- ลำดับดึงความรู้: bootstrap/handoff → project → GCMS → Kotchasan → Now.js → operations
- เมื่อเจอ pattern ใหม่หรือแก้ปัญหายากสำเร็จ ต้องบันทึกกลับ knowledge/memory

อ้างอิง: [.github/instructions/base-nowjs-kotchasan.instructions.md](../instructions/base-nowjs-kotchasan.instructions.md)

### 3.4 กฎสถาปัตยกรรมเฉพาะรีโป (ตัวอย่าง nowjs-booking)
- จุดเข้า frontend คือ `index.html`
- จุดเข้า backend คือ `api.php`, `export.php`, `line/webhook.php`
- routing อิง `Kotchasan/Router.php`
- build อิง `vite.config.js` และ `BUILD_TARGET`

อ้างอิง: [.github/instructions/repo-nowjs-booking.instructions.md](../instructions/repo-nowjs-booking.instructions.md)

### 3.5 กฎ Activate Project
- ให้ตรวจไฟล์สำคัญจริงก่อนตัดสินใจ
- ให้แก้เฉพาะไฟล์ activation/instructions/prompts/docs ที่เกี่ยวข้อง
- ห้ามไปแก้โค้ดแอปที่ไม่เกี่ยวข้องระหว่าง activation
- ถ้าไม่แน่ใจหรือมีข้อขัดแย้ง หรือมีข้อเสนอแนะ ให้สอบถามก่อน ถึงจะลงมือแก้ไขจริง หากได้รับการอนุมัติ

อ้างอิง: [.github/prompts/activate-project.prompt.md](../prompts/activate-project.prompt.md)

## 4) วิธีเริ่มโปรเจ็กต์ใหม่ (ทำตามทีละขั้น)

ใช้ขั้นตอนนี้ทุกครั้ง เพื่อให้ทุกโปรเจ็กต์มีมาตรฐานเดียวกัน

1. สร้างโครงสร้างโฟลเดอร์
	- `.github/instructions/`
	- `.github/prompts/`
	- `.github/templates/` (ถ้าต้องการเก็บ template ในรีโปนั้น)

2. คัดลอกไฟล์ template ไปเป็นไฟล์ active
	- คัดลอก [project-kb-template.instructions.md](instructions/project-kb-template.instructions.md)
	- คัดลอก [repo-nowjs-template.instructions.md](instructions/repo-nowjs-template.instructions.md)

3. ตั้งชื่อไฟล์ให้ตรงรีโปใหม่
	- เช่น `.github/instructions/repo-<repo-name>.instructions.md`

4. สร้าง/ปรับไฟล์ index
	- อัปเดต `.github/copilot-instructions.md` ให้ชี้เฉพาะไฟล์ active ที่มีอยู่จริง

5. สร้าง/ปรับ activate prompt
	- อัปเดต `.github/prompts/activate-project.prompt.md` ให้ตรงชื่อโปรเจ็กต์
	- ระบุรายการไฟล์ที่ต้องตรวจและไฟล์ที่อนุญาตให้แก้ให้ชัด

6. เติมข้อมูลจริงของรีโป — หรือใช้ MCP `project_activate(repo_path=..., apply=true)` ให้ระบบ detect และสร้างให้
	- entry points
	- build/run/test/debug commands
	- docs path และ source-of-truth

7. ล้างไฟล์เก่าที่ไม่ใช้
	- ลบไฟล์ instruction ซ้ำซ้อนใน `.github/` root
	- อย่าเก็บไฟล์ชื่อเก่าที่ไม่ตรงโปรเจ็กต์

8. ตรวจความถูกต้องรอบสุดท้าย
	- ไม่มีการอ้างอิงไฟล์ที่ไม่มีอยู่จริง
	- ไม่มีคำหรือชื่อรีโปเก่าค้างอยู่
	- Activate Project ทำงานแล้วได้ผลลัพธ์ครบตามที่กำหนด

## 5) เช็กลิสต์ที่ควรเปิดคู่กัน

ก่อนขึ้นโปรเจ็กต์ใหม่ ให้เปิดและทำตาม
- [.github/templates/checklists/new-project-activate-checklist.md](checklists/new-project-activate-checklist.md)

ไฟล์นี้จะช่วยลดข้อผิดพลาดแบบเดิมๆ เช่น
- ลืมเปลี่ยนชื่อรีโปใน instruction
- มีไฟล์ legacy ซ้ำซ้อน
- activate prompt อ้างอิงไฟล์ที่ไม่มีอยู่จริง

## 6) ข้อควรระวังที่เจอบ่อย

1. วางไฟล์ instruction ไว้ผิดที่
	- ถ้าไม่อยู่ใน `.github/instructions/` อาจไม่ถูกโหลดตามที่คาด

2. มีทั้งไฟล์ใหม่และไฟล์เก่าที่ซ้ำเนื้อหา
	- ทำให้ agent รับกฎซ้ำซ้อนและตอบไม่สม่ำเสมอ

3. ใช้เทมเพลตแล้วไม่แทนค่า placeholder
	- ทำให้กฎไม่ตรงโปรเจ็กต์จริง

4. ลืมอัปเดตไฟล์ index
	- แม้มีไฟล์จริง แต่ถ้า index ไม่ชี้ อาจไม่ถูกใช้งานตามตั้งใจ

## 7) สรุปสั้นสำหรับคนเริ่มใหม่

ถ้าจำได้แค่ 4 อย่าง ให้จำตามนี้

1. Active อยู่ที่ `.github/instructions/` และ `.github/prompts/`
2. Template อยู่ที่ `.github/templates/`
3. ใช้ base ก่อน แล้วตามด้วย repo-specific
4. ทุกครั้งที่เริ่มรีโปใหม่ ให้ทำตามเช็กลิสต์มาตรฐานจนผ่านครบ
