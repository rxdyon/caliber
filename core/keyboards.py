from aiogram.types import ReplyKeyboardMarkup, KeyboardButton, InlineKeyboardMarkup, InlineKeyboardButton

class KeyboardFactory:
    @staticmethod
    def get_keyboard(mode: str, lang: str = 'ru', is_agent: bool = False) -> ReplyKeyboardMarkup:
        lang_btn = "✦ ENGLISH" if lang == 'ru' else "✦ РУССКИЙ"
        keyboards = {
            "main": ReplyKeyboardMarkup(
                keyboard=[
                    [KeyboardButton(text="✦ AI SUPPORT" if lang == 'en' else "✦ ИИ-ПОДДЕРЖКА"),
                     KeyboardButton(text="❓ ASK QUESTION" if lang == 'en' else "❓ ЗАДАТЬ ВОПРОС")],
                    [KeyboardButton(text="✦ COMPLAINT" if lang == 'en' else "✦ ЖАЛОБА"),
                     KeyboardButton(text="✦ REPORT BUG" if lang == 'en' else "✦ БАГ-РЕПОРТ")],
                    [KeyboardButton(text=lang_btn)]
                ],
                resize_keyboard=True
            ),
            "ai": ReplyKeyboardMarkup(
                keyboard=[
                    [KeyboardButton(text="✦ END" if lang == 'en' else "✦ ЗАВЕРШИТЬ")],
                    [KeyboardButton(text=lang_btn)]
                ],
                resize_keyboard=True
            ),
            "action": ReplyKeyboardMarkup(
                keyboard=[
                    [KeyboardButton(text="✦ CANCEL" if lang == 'en' else "✦ ОТМЕНА")],
                    [KeyboardButton(text=lang_btn)]
                ],
                resize_keyboard=True
            ),
            "admin": ReplyKeyboardMarkup(
                keyboard=[
                    [KeyboardButton(text="✦ STAFF" if lang == 'en' else "✦ ШТАТ"),
                     KeyboardButton(text="✦ MODERATE" if lang == 'en' else "✦ МОДЕРАЦИЯ")],
                    [KeyboardButton(text="✦ BROADCAST" if lang == 'en' else "✦ РАССЫЛКА"),
                     KeyboardButton(text="◀ BACK" if lang == 'en' else "◀ НАЗАД")],
                    [KeyboardButton(text=lang_btn)]
                ],
                resize_keyboard=True
            ),
            "manage_agents": ReplyKeyboardMarkup(
                keyboard=[
                    [KeyboardButton(text="✦ ADD" if lang == 'en' else "✦ ДОБАВИТЬ"),
                     KeyboardButton(text="✦ REMOVE" if lang == 'en' else "✦ УДАЛИТЬ")],
                    [KeyboardButton(text="✦ INVITE" if lang == 'en' else "✦ ИНВАЙТ")],
                    [KeyboardButton(text="◀ BACK" if lang == 'en' else "◀ НАЗАД")],
                    [KeyboardButton(text=lang_btn)]
                ],
                resize_keyboard=True
            ),
            "moderate": ReplyKeyboardMarkup(
                keyboard=[
                    [KeyboardButton(text="✦ KICK" if lang == 'en' else "✦ КИК"),
                     KeyboardButton(text="✦ MUTE" if lang == 'en' else "✦ МУТ")],
                    [KeyboardButton(text="✦ WARN" if lang == 'en' else "✦ ВАРН"),
                     KeyboardButton(text="✦ BAN" if lang == 'en' else "✦ БАН")],
                    [KeyboardButton(text="✦ UNBAN" if lang == 'en' else "✦ РАЗБАН")],
                    [KeyboardButton(text="◀ BACK" if lang == 'en' else "◀ НАЗАД")],
                    [KeyboardButton(text=lang_btn)]
                ],
                resize_keyboard=True
            ),
            "response": ReplyKeyboardMarkup(
                keyboard=[
                    [KeyboardButton(text="✦ REPLY" if lang == 'en' else "✦ ОТВЕТИТЬ"),
                     KeyboardButton(text="✦ LIST" if lang == 'en' else "✦ СПИСОК")],
                    [KeyboardButton(text="◀ BACK" if lang == 'en' else "◀ НАЗАД")],
                    [KeyboardButton(text=lang_btn)]
                ],
                resize_keyboard=True
            )
        }
        keyboard = keyboards.get(mode, keyboards["main"])
        if is_agent and mode == "main":
            admin_btn = "✦ ADMIN" if lang == 'en' else "✦ АДМИН"
            reply_btn = "✦ REPLY MENU" if lang == 'en' else "✦ МЕНЮ"
            keyboard.keyboard.insert(0, [KeyboardButton(text=admin_btn)])
            keyboard.keyboard.insert(1, [KeyboardButton(text=reply_btn)])
        return keyboard

    @staticmethod
    def get_question_keyboard(pending_questions: dict) -> InlineKeyboardMarkup:
        keyboard = InlineKeyboardMarkup(inline_keyboard=[])
        for token, data in pending_questions.items():
            button_text = f"✦ {token[:8]}..."
            keyboard.inline_keyboard.append([
                InlineKeyboardButton(text=button_text, callback_data=f"answer_{token}")
            ])
        keyboard.inline_keyboard.append([
            InlineKeyboardButton(text="◀ BACK", callback_data="back_to_response")
        ])
        return keyboard