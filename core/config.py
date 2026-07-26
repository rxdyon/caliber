# core/config.py
import os
import logging

class Config:
    BOT_TOKEN: str = os.getenv("BOT_TOKEN", "")
    ADMIN_CHAT_ID: int = int(os.getenv("ADMIN_CHAT_ID", "0"))
    LOG_LEVEL: str = os.getenv("LOG_LEVEL", "INFO")
    PROJECT_NAME: str = "project"
    
    DATA_DIR: str = "data"
    RULES_FILE: str = f"{DATA_DIR}/general_rules.txt"
    AGENTS_FILE: str = f"{DATA_DIR}/chat_roles.json"
    INVITES_FILE: str = f"{DATA_DIR}/invites.json"
    TOKENS_FILE: str = f"{DATA_DIR}/tokens.json"
    PREFIXES_FILE: str = f"{DATA_DIR}/prefixes.json"
    RULES_DATA_FILE: str = f"{DATA_DIR}/rules.json"
    LOGS_FILE: str = f"{DATA_DIR}/agent_logs.json"
    MESSAGES_FILE: str = f"{DATA_DIR}/messages.json"
    USER_DB_FILE: str = f"{DATA_DIR}/user_db.json"
    MODERATION_CONFIG: str = f"{DATA_DIR}/moderation_config.json"
    
    AI_MODEL: str = "gpt-4o-mini"
    AI_TEMPERATURE: float = 0.1
    AI_TIMEOUT: int = 15
    AI_CONTEXT_SIZE: int = 6
    
    SPAM_WINDOW: int = 60
    SPAM_LIMIT: int = 25
    QUESTION_COOLDOWN: int = 15
    DEFAULT_MUTE_MINUTES: int = 5
    DEFAULT_BAN_HOURS: int = 24
    
    @classmethod
    def validate(cls) -> bool:
        if not cls.BOT_TOKEN or not cls.ADMIN_CHAT_ID:
            logging.error("BOT_TOKEN and ADMIN_CHAT_ID are required!")
            return False
        return True